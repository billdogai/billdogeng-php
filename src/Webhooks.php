<?php

declare(strict_types=1);

namespace BillDogEng;

/**
 * Verify a BillDog webhook delivery.
 *
 * The contract every BillDog server SDK follows is
 * native-sdks/_test-fixtures/server/webhook_verify.json: the signature is the
 * lowercase-hex HMAC-SHA256 of "{timestamp}.{raw body}", keyed with the whole
 * secret (including "whsec_"). It is read from X-BillDog-Signature, from
 * webhook-signature ("v1,<hex>" entries, both secrets during a rotation) and
 * from X-Signature (comma-separated); any match passes. The timestamp
 * (X-BillDog-Timestamp, else webhook-timestamp, else X-Timestamp, unix seconds)
 * must be within the tolerance of now, so a captured delivery cannot be
 * replayed later.
 */
final class Webhooks
{
    /** How far a delivery's timestamp may be from now, in seconds. */
    public const TOLERANCE_SECONDS = 300;

    /**
     * True when the delivery is signed with `$secret` and recent. Pass the body
     * exactly as received (`file_get_contents('php://input')`), not a re-encoded
     * array; header names are matched case-insensitively.
     *
     * @param array<string,string|array<int,string>> $headers
     */
    public static function verify(
        string $body,
        array $headers,
        string $secret,
        int $toleranceSeconds = self::TOLERANCE_SECONDS,
        ?int $now = null
    ): bool {
        $timestamp = trim(self::first($headers, 'x-billdog-timestamp', 'webhook-timestamp', 'x-timestamp'));
        if ($timestamp === '' || !ctype_digit($timestamp) || strlen($timestamp) > 18) {
            return false;
        }
        if (abs(($now ?? time()) - (int) $timestamp) > $toleranceSeconds) {
            return false;
        }
        $expected = hash_hmac('sha256', $timestamp . '.' . $body, $secret);
        $ok = false;
        foreach (self::signatures($headers) as $candidate) {
            if (hash_equals($expected, $candidate)) {
                $ok = true;
            }
        }
        return $ok;
    }

    /** @param array<string,string|array<int,string>> $headers */
    private static function header(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp((string) $key, $name) === 0) {
                $v = is_array($value) ? ($value[0] ?? '') : $value;
                return (string) $v;
            }
        }
        return '';
    }

    /** @param array<string,string|array<int,string>> $headers */
    private static function first(array $headers, string ...$names): string
    {
        foreach ($names as $name) {
            $v = self::header($headers, $name);
            if ($v !== '') {
                return $v;
            }
        }
        return '';
    }

    /**
     * @param array<string,string|array<int,string>> $headers
     * @return array<int,string>
     */
    private static function signatures(array $headers): array
    {
        $out = [trim(self::header($headers, 'x-billdog-signature'))];
        foreach (explode(' ', self::header($headers, 'webhook-signature')) as $entry) {
            if (str_starts_with($entry, 'v1,')) {
                $out[] = substr($entry, 3);
            }
        }
        foreach (explode(',', self::header($headers, 'x-signature')) as $entry) {
            $out[] = trim($entry);
        }
        return array_values(array_map('strtolower', array_filter($out, fn (string $s) => $s !== '')));
    }
}
