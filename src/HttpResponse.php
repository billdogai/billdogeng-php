<?php

declare(strict_types=1);

namespace BillDogEng;

/**
 * Minimal HTTP response value object returned by an {@see HttpHandler}.
 * Mirrors the small slice of the `fetch` Response the SDK actually uses.
 */
final class HttpResponse
{
    /**
     * @param int                  $status  HTTP status code (0 = network failure / timeout).
     * @param string               $body    Raw response body text.
     * @param array<string,string> $headers Response headers, names lowercased (e.g. `retry-after`).
     */
    public function __construct(
        public readonly int $status,
        public readonly string $body,
        public readonly array $headers = []
    ) {
    }
}
