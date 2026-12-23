<?php

declare(strict_types=1);

namespace BillDogEng\Tests;

use BillDogEng\BillDogEng;
use BillDogEng\BillDogEngException;
use BillDogEng\HttpHandler;
use BillDogEng\HttpResponse;
use PHPUnit\Framework\TestCase;

/** A message goes out once; a retried survey response is recorded once. */
final class SendOnceTest extends TestCase
{
    /** @var array<int,array<string,mixed>> */
    private array $bodies = [];

    /** A client whose requests get these statuses in turn (0 = timeout or network error). */
    private function client(int ...$statuses): BillDogEng
    {
        $handler = new class ($this->bodies, $statuses) implements HttpHandler {
            public function __construct(private array &$bodies, private array $statuses)
            {
            }

            public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): HttpResponse
            {
                $this->bodies[] = json_decode((string) $body, true);
                $status = array_shift($this->statuses) ?? 200;
                return new HttpResponse($status, $status === 200 ? '{"success":true,"data":{"sent":1}}' : '');
            }
        };
        return new BillDogEng('bd_test_x', ['maxRetries' => 3], $handler, static function (): void {
        });
    }

    private function dispatch(BillDogEng $bd): mixed
    {
        return $bd->messaging->dispatch([
            'projectId' => 'p', 'channel' => 'push', 'content' => ['title' => 'Hi'], 'accessToken' => 'jwt',
        ]);
    }

    /** @dataProvider ambiguousFailures */
    public function testDispatchIsNotRepeated(int $status): void
    {
        try {
            $this->dispatch($this->client($status));
            $this->fail('expected the failure to reach the caller');
        } catch (BillDogEngException $e) {
            $this->assertSame($status, $e->status);
        }
        $this->assertCount(1, $this->bodies);
    }

    /** @return array<string,array{int}> */
    public static function ambiguousFailures(): array
    {
        return ['timeout' => [0], '408' => [408], '500' => [500]];
    }

    public function testDispatchIsRetriedAfter429(): void
    {
        $this->assertSame(['sent' => 1], $this->dispatch($this->client(429)));
        $this->assertCount(2, $this->bodies);
    }

    public function testRetriedSubmitCarriesOneKey(): void
    {
        $this->client(503)->surveys->submit('s', []);
        $this->assertNotEmpty($this->bodies[0]['idempotency_key']);
        $this->assertSame($this->bodies[0]['idempotency_key'], $this->bodies[1]['idempotency_key']);
    }

    public function testKeyRules(): void
    {
        $bd = $this->client();
        $bd->surveys->start('s');
        $bd->surveys->submit('s', []);
        $bd->surveys->submit('s', [], ['respondentId' => 'r']);
        $bd->surveys->submit('s', [], ['idempotencyKey' => 'mine']);
        $this->assertNotSame($this->bodies[0]['idempotency_key'], $this->bodies[1]['idempotency_key']);
        $this->assertArrayNotHasKey('idempotency_key', $this->bodies[2]);
        $this->assertSame('mine', $this->bodies[3]['idempotency_key']);
    }
}
