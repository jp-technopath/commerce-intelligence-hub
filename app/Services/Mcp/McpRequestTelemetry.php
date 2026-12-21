<?php

namespace App\Services\Mcp;

/**
 * Per-request counter tracking upstream commerce API calls and cache hits/misses
 * during an MCP tool execution without polluting tool business payloads.
 */
class McpRequestTelemetry
{
    private int $outboundApiCalls = 0;

    private int $cacheHits = 0;

    private int $cacheMisses = 0;

    public static function current(): self
    {
        $request = app()->bound('request') ? request() : null;
        if ($request && $request->attributes->get('mcp_telemetry') instanceof self) {
            return $request->attributes->get('mcp_telemetry');
        }

        if (app()->bound(self::class)) {
            return app(self::class);
        }

        $instance = new self();
        app()->instance(self::class, $instance);

        return $instance;
    }

    public function recordOutboundApiCall(int $count = 1): void
    {
        $this->outboundApiCalls += max(0, $count);
    }

    public function recordCacheHit(int $count = 1): void
    {
        $this->cacheHits += max(0, $count);
    }

    public function recordCacheMiss(int $count = 1): void
    {
        $this->cacheMisses += max(0, $count);
    }

    public function outboundApiCalls(): int
    {
        return $this->outboundApiCalls;
    }

    public function cacheHits(): int
    {
        return $this->cacheHits;
    }

    public function cacheMisses(): int
    {
        return $this->cacheMisses;
    }

    public function reset(): void
    {
        $this->outboundApiCalls = 0;
        $this->cacheHits = 0;
        $this->cacheMisses = 0;
    }
}
