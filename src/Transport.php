<?php

declare(strict_types=1);

namespace BillDogEng;

/**
 * Thin HTTP client around an {@see HttpHandler} with:
 *  - per-request timeout
 *  - optional gzip request bodies (when large enough to benefit)
 *  - retry for 5xx / 429 / network errors, waiting the server's Retry-After
 *    when it sent one, else 1s, 2s, 4s …
 *  - unwrapping of the `{ success, data, meta }` envelope (required on 2xx)
 */
final class Transport
{
    private const GZIP_THRESHOLD_BYTES = 1024;

    /** Retry timing, shared by every BillDog server SDK (native-sdks/_test-fixtures/server/retry_after.json). */
    public const RETRY_AFTER_MAX_SECONDS = 60;
    public const BACKOFF_BASE_MS = 1000;

    /**
     * Milliseconds to wait before retry number `$attempt` (from 1), or null to stop now. A
     * Retry-After of whole seconds up to RETRY_AFTER_MAX_SECONDS is the wait; a longer one means
     * the limit will not clear soon, so the error is thrown instead of waiting; anything else
     * falls back to exponential backoff.
     */
    public static function retryDelayMs(int $attempt, ?string $retryAfter): ?int
    {
        $raw = trim($retryAfter ?? '');
        if ($raw !== '' && ctype_digit($raw)) {
            if (strlen($raw) > 9) {
                return null;
            }
            $seconds = (int) $raw;
            return $seconds <= self::RETRY_AFTER_MAX_SECONDS ? $seconds * 1000 : null;
        }
        return self::BACKOFF_BASE_MS * (2 ** ($attempt - 1));
    }

    public function __construct(
        private readonly string $host,
        private readonly float $requestTimeoutSeconds,
        private readonly bool $gzip,
        private readonly int $maxRetries,
        private readonly HttpHandler $handler,
        private readonly bool $enableLogging,
        /** Sleep function (seconds) — overridable in tests to avoid real waits. */
        private $sleeper = null
    ) {
        if ($this->sleeper === null) {
            $this->sleeper = static function (float $seconds): void {
                usleep((int) round($seconds * 1_000_000));
            };
        }
    }

    private function log(string $message): void
    {
        if ($this->enableLogging) {
            error_log('[BilldogEng] ' . $message);
        }
    }

    private static function isRetryable(int $status): bool
    {
        return $status === 0 || $status === 408 || $status === 429 || ($status >= 500 && $status <= 599);
    }

    /**
     * Perform a POST (or GET when $body is null) request with retry/backoff.
     * Returns the parsed JSON body, unwrapped from the standard envelope.
     *
     * @param array<string,string> $headers
     * @param bool $sendOnce for a call that acts each time it arrives (a message send). After a
     *   timeout, a network error or a 5xx the server may already have acted, so only a 429, which
     *   is refused before any work, is retried.
     * @throws BillDogEngException after the final retry fails.
     */
    public function request(
        string $path,
        mixed $body,
        array $headers = [],
        bool $gzip = true,
        bool $sendOnce = false
    ): mixed
    {
        $url = $this->host . $path;
        $maxAttempts = $this->maxRetries + 1;
        $lastError = null;

        for ($attempt = 0; $attempt < $maxAttempts; $attempt++) {
            $retryAfter = null;
            try {
                return $this->attempt($url, $body, $headers, $gzip, null, $retryAfter);
            } catch (BillDogEngException $e) {
                $lastError = $e;
                $retryable = $sendOnce ? $e->status === 429 : self::isRetryable($e->status);
                if (!$retryable || $attempt === $maxAttempts - 1) {
                    throw $e;
                }
                // Retry-After when the server sent one (every 429 does), else 1s, 2s, 4s …
                $delay = self::retryDelayMs($attempt + 1, $retryAfter);
                if ($delay === null) {
                    $this->log("request failed (status {$e->status}); Retry-After is beyond "
                        . self::RETRY_AFTER_MAX_SECONDS . 's, not retrying');
                    throw $e;
                }
                $this->log("request failed (status {$e->status}), retry " . ($attempt + 1)
                    . "/{$this->maxRetries} after {$delay}ms → {$path}: {$e->getMessage()}");
                ($this->sleeper)($delay / 1000);
            }
        }

        throw $lastError ?? new BillDogEngException('request failed', 0);
    }

    /**
     * One try, for a caller that must not wait: no retry, and `$maxSeconds` at most.
     *
     * @param array<string,string> $headers
     * @throws BillDogEngException when it fails.
     */
    public function requestOnce(string $path, mixed $body, array $headers, bool $gzip, float $maxSeconds): mixed
    {
        // A configured 0 means no limit to cURL.
        $timeout = $this->requestTimeoutSeconds > 0 ? min($this->requestTimeoutSeconds, $maxSeconds) : $maxSeconds;
        return $this->attempt($this->host . $path, $body, $headers, $gzip, $timeout);
    }

    /**
     * @param array<string,string> $headers
     */
    private function attempt(string $url, mixed $body, array $headers, bool $gzip, ?float $timeout = null, ?string &$retryAfter = null): mixed
    {
        $requestHeaders = array_merge([
            'Content-Type' => 'application/json',
            'User-Agent' => 'billdogeng-php',
        ], $headers);

        $payload = null;
        $method = 'GET';
        if ($body !== null) {
            $method = 'POST';
            $json = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($json === false) {
                throw new BillDogEngException('failed to encode request body', 0, 'ENCODE_ERROR');
            }
            $useGzip = $this->gzip && $gzip && strlen($json) >= self::GZIP_THRESHOLD_BYTES;
            if ($useGzip) {
                $requestHeaders['Content-Encoding'] = 'gzip';
                $payload = gzencode($json, 6);
            } else {
                $payload = $json;
            }
        }

        $res = $this->handler->send($method, $url, $requestHeaders, $payload, $timeout ?? $this->requestTimeoutSeconds);

        $parsed = null;
        if ($res->body !== '') {
            $decoded = json_decode($res->body, true);
            $parsed = json_last_error() === JSON_ERROR_NONE ? $decoded : $res->body;
        }

        if ($res->status === 0) {
            throw new BillDogEngException(
                'network error: ' . ($res->body !== '' ? $res->body : 'unknown'),
                0,
                'NETWORK_ERROR'
            );
        }

        if ($res->status < 200 || $res->status >= 300) {
            $retryAfter = $res->headers['retry-after'] ?? null;
            $code = null;
            $message = "HTTP {$res->status}";
            if (is_array($parsed) && isset($parsed['error']) && is_array($parsed['error'])) {
                $code = $parsed['error']['code'] ?? null;
                $message = $parsed['error']['message'] ?? $message;
            }
            throw new BillDogEngException($message, $res->status, $code, $parsed);
        }

        // Every endpoint answers the standard `{ success, data, meta }` envelope,
        // and `data` is the payload. The one exception is a quota refusal: a 200
        // whose `quota_limited` sits deliberately TOP LEVEL, outside the envelope
        // and with no `data`, so a client checks one place on every endpoint. It
        // is returned whole — unwrapping it would hand the analytics layer nothing
        // and the flush would report success for events that were discarded.
        // Anything else is not a BillDog answer and is refused, never read as a
        // payload.
        if (is_array($parsed) && array_key_exists('quota_limited', $parsed)) {
            return $parsed;
        }
        if (is_array($parsed)
            && ($parsed['success'] ?? null) === true
            && array_key_exists('data', $parsed)
        ) {
            return $parsed['data'];
        }

        throw new BillDogEngException(
            'malformed response: expected the { success, data } envelope',
            $res->status,
            'MALFORMED_RESPONSE',
            $parsed
        );
    }
}
