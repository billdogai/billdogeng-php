<?php

declare(strict_types=1);

namespace BillDogEng\Tests;

use BillDogEng\BillDogEng;
use BillDogEng\BillDogEngException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Events leave the process, and sending them never breaks or holds up the host app. */
final class EventDeliveryTest extends TestCase
{
    /** @return array<int,string> names of the events the stub received */
    private static function names(StubServer $stub): array
    {
        $names = [];
        foreach ($stub->requests as $r) {
            array_push($names, ...array_column($r->body['events'] ?? [], 'event_name'));
        }
        return $names;
    }

    /**
     * Runs tests/fixtures/host-app.php in its own process, serving its requests from `$stub`
     * until it ends. Without a stub its requests hang. Returns [output, seconds].
     *
     * @param array<string,mixed> $options
     * @return array{0:string,1:float}
     */
    private function hostApp(string $binary, array $options, int $events, string $end = '', ?StubServer $stub = null): array
    {
        if (!is_executable($binary)) {
            $this->markTestSkipped("{$binary} is not installed");
        }
        $silent = stream_socket_server('tcp://127.0.0.1:0');
        $options += ['host' => $stub?->url() ?? 'http://' . stream_socket_get_name($silent, false)];
        $start = microtime(true);
        $process = proc_open(
            [$binary, __DIR__ . '/fixtures/host-app.php'],
            [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            null,
            ['BD_OPTIONS' => json_encode($options), 'BD_EVENTS' => (string) $events, 'BD_END' => $end]
        );
        while (proc_get_status($process)['running']) {
            try {
                $stub === null ? usleep(20_000) : $stub->serveNext(0.1);
            } catch (\RuntimeException) {
                // Nothing to serve yet.
            }
        }
        $output = (string) stream_get_contents($pipes[1]);
        proc_close($process);
        return [$output, microtime(true) - $start];
    }

    /** @return array<string,array{0:string,1:string}> */
    public static function ends(): array
    {
        return [
            'script end' => [PHP_BINARY, ''],
            'web request end' => [PHP_BINDIR . '/php-cgi', ''],
            'fatal error' => [PHP_BINARY, 'fatal'],
            'client dropped by a worker' => [PHP_BINARY, 'dropped'],
        ];
    }

    #[DataProvider('ends')]
    public function testQueuedEventsAreSentWithoutAFlushCall(string $binary, string $end): void
    {
        $stub = new StubServer(static fn (): array => StubServer::envelope(['processed' => 2]));
        $this->hostApp($binary, [], 2, $end, $stub);
        $this->assertSame(['event-0', 'event-1'], self::names($stub));
    }

    public function testAnUnreachableServerHoldsUpAWebRequestForSecondsAtMost(): void
    {
        // 45 events pass the batch size of 20 many times over; identify() also writes the profile.
        [$output, $seconds] = $this->hostApp(PHP_BINDIR . '/php-cgi', [], 45, 'identify');
        $this->assertStringEndsWith('page done', $output);
        $this->assertLessThan(8, $seconds);
    }

    public function testLoggingWorksInAWebRequest(): void
    {
        $stub = new StubServer(static fn (): array => StubServer::envelope(['processed' => 1]));
        [$output] = $this->hostApp(PHP_BINDIR . '/php-cgi', ['enableLogging' => true, 'flushAt' => 1], 1, '', $stub);
        $this->assertStringEndsWith('page done', $output);
    }

    public function testAForkedChildSendsOnlyItsOwnEvents(): void
    {
        if (!function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl is not installed');
        }
        $stub = new StubServer(static fn (): array => StubServer::envelope(['processed' => 1]));
        $this->hostApp(PHP_BINARY, [], 1, 'fork', $stub);
        $this->assertSame(['child', 'event-0'], self::names($stub));
    }

    public function testCaptureTriesOnceKeepsTheEventsAndWaitsBeforeTryingAgain(): void
    {
        $stub = new StubServer(static fn (): array => StubServer::raw([], 503));
        $sleeps = 0;
        $bd = new BillDogEng(
            'bd_test_x',
            ['host' => $stub->url(), 'flushAt' => 2, 'maxRetries' => 1],
            new LoopbackHttpHandler($stub),
            static function () use (&$sleeps): void {
                $sleeps++;
            }
        );
        foreach (['a', 'b', 'c'] as $event) {
            $bd->capture('user-1', $event);
        }
        $this->assertCount(1, $stub->requests);
        $this->assertSame(0, $sleeps);
        $this->assertSame(3, $bd->queueLength());

        // An explicit flush still retries and reports the failure.
        try {
            $bd->flush();
            $this->fail('flush() should throw');
        } catch (BillDogEngException $e) {
            $this->assertSame(503, $e->status);
        }
        $this->assertCount(3, $stub->requests);
        $this->assertSame(3, $bd->queueLength());
    }

    public function testOneEventThatIsNotJsonDoesNotBlockTheQueue(): void
    {
        $stub = new StubServer(static fn (): array => StubServer::envelope(['processed' => 2]));
        $bd = new BillDogEng(
            'bd_test_x',
            ['host' => $stub->url(), 'maxRetries' => 0],
            new LoopbackHttpHandler($stub)
        );
        $bd->capture('user-1', 'bad', ['name' => "caf\xE9", 'ratio' => NAN]);
        $bd->capture('user-1', 'good');
        $bd->flush();
        $this->assertSame(['bad', 'good'], self::names($stub));
        $this->assertSame("caf\u{FFFD}", $stub->requests[0]->body['events'][0]['properties']['name']);
    }
}
