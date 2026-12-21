<?php

declare(strict_types=1);

namespace App\Services\Intelligence\CustomerIntelligence\Contracts;

use App\Models\Client;

/**
 * Layer C contract for read-only metadata descriptors over verified Forge
 * performance sources (Commerce sales, GA4, Clarity, Klaviyo, Findings, New Relic).
 *
 * Phase 3 establishes the non-PII architectural interface and capability manifest;
 * dedicated analytics query tools remain deferred.
 */
interface PerformanceIntelligenceSourceInterface
{
    public function sourceKey(): string;

    /**
     * @return array<string, mixed>
     */
    public function describeCapability(Client $client): array;
}
