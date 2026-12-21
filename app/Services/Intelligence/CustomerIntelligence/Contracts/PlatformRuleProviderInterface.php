<?php

declare(strict_types=1);

namespace App\Services\Intelligence\CustomerIntelligence\Contracts;

use App\Models\Client;

/**
 * Layer B contract for platform-specific operational knowledge, deterministic
 * catalog/content validation rules, and platform security policies (Adobe
 * Commerce / Magento 2, future Shopify, etc.) that extend Layer A without
 * duplicating customer business knowledge.
 */
interface PlatformRuleProviderInterface
{
    public function platformKey(): string;

    /**
     * @return array{
     *     platform: string,
     *     schema_version: string|null,
     *     configuration_version: int|null,
     *     config_hash: string|null,
     *     activated_at: string|null,
     *     platform_knowledge: array<string, mixed>,
     *     rules: array<string, mixed>,
     *     policy: array<string, mixed>,
     *     governance_classes: array<string, string>,
     *     layer_b_fingerprint: string
     * }
     */
    public function resolvePlatformContext(Client $client): array;
}
