<?php

declare(strict_types=1);

namespace BillDogEng\Tests;

use BillDogEng\BillDogEng;
use PHPUnit\Framework\TestCase;

/** What the server decides reaches the caller. Mirrors node/test/remote-flags.test.ts. */
final class RemoteFlagsTest extends TestCase
{
    private StubServer $stub;

    protected function setUp(): void
    {
        $this->stub = new StubServer(fn (CapturedRequest $req): array => StubServer::envelope(match ($req->path) {
            '/feature-flag-definitions' => ['flags' => [[
                'key' => 'multi', 'active' => true, 'rollout_percentage' => 100, 'requires_server_evaluation' => true,
                'variants' => [
                    ['key' => 'a', 'rollout_percentage' => 50, 'payload' => ['price' => 1]],
                    ['key' => 'b', 'rollout_percentage' => 50, 'payload' => ['price' => 2]],
                ],
            ]]],
            '/experiment-config' => [
                'feature_flags' => ['multi' => true, 'off' => false, 'plain' => true],
                'feature_flag_values' => ['multi' => 'b', 'off' => false],
            ],
            default => ['processed' => 1],
        }));
    }

    private function client(array $opts = []): BillDogEng
    {
        return new BillDogEng('bd_test_x', $opts + ['host' => $this->stub->url()], new LoopbackHttpHandler($this->stub));
    }

    public function testReturnsTheVariantTheServerChose(): void
    {
        $bd = $this->client();
        self::assertSame('b', $bd->getFeatureFlag('multi', 'alice'));
        self::assertSame(['multi' => 'b', 'off' => false, 'plain' => true], $bd->getAllFlags('alice'));
        $bd->shutdown();
    }

    public function testLocalModeMapsTheServersVariantToItsPayload(): void
    {
        $bd = $this->client(['localEvaluation' => true]);
        self::assertSame(['price' => 2], $bd->getFeatureFlagPayload('multi', 'alice'));
        $bd->shutdown();
    }

    public function testSendsCountryPlatformAndVersionsAsStringsOnly(): void
    {
        $bd = $this->client();
        $bd->getFeatureFlag('multi', 'alice', [
            'country' => 'IN',
            'sdkVersion' => '',
            'personProperties' => ['country' => 'US', 'platform' => 'ios', 'app_version' => 2],
        ]);
        $body = $this->stub->requests[0]->body;
        self::assertSame(['IN', 'ios'], [$body['country'], $body['platform']]);
        self::assertArrayNotHasKey('app_version', $body);
        self::assertArrayNotHasKey('sdk_version', $body);
        $bd->shutdown();
    }
}
