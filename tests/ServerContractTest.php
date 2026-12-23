<?php

declare(strict_types=1);

namespace BillDogEng\Tests;

use BillDogEng\BillDogEng;
use BillDogEng\BillDogEngException;
use BillDogEng\Transport;
use BillDogEng\Webhooks;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The server-SDK contract shared by all nine BillDog server SDKs
 * (native-sdks/_test-fixtures/server): webhook verification (ledger row 65)
 * and Retry-After (ledger row 66).
 */
final class ServerContractTest extends TestCase
{
    private static function contract(string $name): array
    {
        $raw = file_get_contents(__DIR__ . '/../../_test-fixtures/server/' . $name);
        self::assertIsString($raw, "the contract {$name} is REQUIRED");
        return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
    }

    public static function webhookCases(): array
    {
        $c = self::contract('webhook_verify.json');
        $out = [];
        foreach ($c['cases'] as $case) {
            $out[$case['name']] = [$c['secret'], $case];
        }
        return $out;
    }

    public static function retryCases(): array
    {
        $out = [];
        foreach (self::contract('retry_after.json')['cases'] as $case) {
            $out[$case['name']] = [$case];
        }
        return $out;
    }

    public function testConstantsMatchTheContract(): void
    {
        $this->assertSame(self::contract('webhook_verify.json')['tolerance_seconds'], Webhooks::TOLERANCE_SECONDS);
        $r = self::contract('retry_after.json');
        $this->assertSame($r['max_wait_seconds'], Transport::RETRY_AFTER_MAX_SECONDS);
        $this->assertSame($r['backoff_base_ms'], Transport::BACKOFF_BASE_MS);
    }

    #[DataProvider('webhookCases')]
    public function testWebhookVerify(string $secret, array $case): void
    {
        $this->assertSame($case['valid'], Webhooks::verify($case['body'], $case['headers'], $secret, Webhooks::TOLERANCE_SECONDS, $case['now']));
    }

    #[DataProvider('retryCases')]
    public function testRetryDelay(array $case): void
    {
        $this->assertSame($case['delay_ms'], Transport::retryDelayMs($case['attempt'], $case['retry_after']));
    }

    private static function limited(string $retryAfter): array
    {
        return [
            'status' => 429,
            'headers' => ['Retry-After' => $retryAfter],
            'body' => json_encode(['success' => false, 'error' => ['code' => 'RATE_LIMITED', 'message' => 'slow down']]),
        ];
    }

    public function testTransportWaitsTheRetryAfterA429Sends(): void
    {
        $sleeps = [];
        $stub = new StubServer(fn (CapturedRequest $r, int $hits): array =>
            $hits === 0 ? self::limited('7') : StubServer::envelope(['processed' => 1]));
        $bd = new BillDogEng('bd_test_x', ['host' => $stub->url(), 'flushAt' => 100, 'maxRetries' => 3],
            new LoopbackHttpHandler($stub), function (float $s) use (&$sleeps): void { $sleeps[] = $s; });
        $bd->capture('user-1', 'event');
        $bd->flush();
        $bd->shutdown();
        $this->assertSame([7.0], array_slice($sleeps, 0, 1), 'waits the 7s the server asked for, not the 1s backoff');
        $ingest = array_filter($stub->requests, fn (CapturedRequest $r) => $r->path === '/ingest-events');
        $this->assertCount(2, $ingest);
    }

    public function testARetryAfterBeyondTheCapIsNotWaited(): void
    {
        $sleeps = [];
        $stub = new StubServer(fn (CapturedRequest $r, int $hits): array => self::limited('3600'));
        $bd = new BillDogEng('bd_test_x', ['host' => $stub->url(), 'flushAt' => 100, 'maxRetries' => 3],
            new LoopbackHttpHandler($stub), function (float $s) use (&$sleeps): void { $sleeps[] = $s; });
        $bd->capture('user-1', 'event');
        try {
            $bd->flush();
            $this->fail('flush should throw the 429');
        } catch (BillDogEngException $e) {
            $this->assertSame(429, $e->status);
        }
        $this->assertSame([], $sleeps);
        $ingest = array_filter($stub->requests, fn (CapturedRequest $r) => $r->path === '/ingest-events');
        $this->assertCount(1, $ingest);
    }
}
