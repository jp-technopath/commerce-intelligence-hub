<?php

declare(strict_types=1);

namespace App\Services\Intelligence\CustomerIntelligence;

use App\Enums\CustomerIntelligenceGovernanceClass;
use App\Models\Client;
use App\Services\Intelligence\CustomerIntelligence\Contracts\PlatformRuleProviderInterface;
use InvalidArgumentException;

/**
 * Platform-independent Shared Customer Intelligence orchestrator.
 *
 * Unifies Layer A (Shared Business Knowledge), Layer B (Platform Rules & Security
 * Policies), and Layer C (Verified Performance Intelligence Manifest) under strict
 * tenant scoping and 4-class governance separation.
 */
class CustomerIntelligenceService
{
    /**
     * @var array<string, PlatformRuleProviderInterface>
     */
    private array $platformProviders = [];

    public function __construct(
        protected SharedCustomerKnowledgeProvider $sharedKnowledgeProvider = new SharedCustomerKnowledgeProvider(),
        MagentoPlatformRuleProvider $magentoProvider = new MagentoPlatformRuleProvider(),
        protected PerformanceIntelligenceRegistry $performanceRegistry = new PerformanceIntelligenceRegistry(),
    ) {
        $this->registerPlatformProvider($magentoProvider);
    }

    public function registerPlatformProvider(PlatformRuleProviderInterface $provider): void
    {
        $this->platformProviders[$provider->platformKey()] = $provider;
    }

    public function platformProvider(string $platformKey): PlatformRuleProviderInterface
    {
        if (! isset($this->platformProviders[$platformKey])) {
            throw new InvalidArgumentException("No Customer Intelligence platform provider registered for [{$platformKey}].");
        }

        return $this->platformProviders[$platformKey];
    }

    /**
     * @return list<string>
     */
    public function registeredPlatforms(): array
    {
        return array_keys($this->platformProviders);
    }

    /**
     * Resolve the full 3-layer customer intelligence envelope for any Forge module.
     *
     * @return array<string, mixed>
     */
    public function resolveEnvelope(Client $client, string $platformKey = 'adobe_commerce'): array
    {
        $layerA = $this->sharedKnowledgeProvider->resolve($client);
        $layerB = $this->platformProvider($platformKey)->resolvePlatformContext($client);
        $layerC = $this->performanceRegistry->describeForClient($client);

        $combinedFingerprint = hash(
            'sha256',
            ($layerA['layer_a_fingerprint'] ?? '') . '|' . ($layerB['layer_b_fingerprint'] ?? '')
        );

        return [
            'client_id' => $client->id,
            'client_slug' => $client->slug,
            'platform' => $platformKey,
            'layer_a_shared_business_knowledge' => $layerA,
            'layer_b_platform_rules_and_policy' => $layerB,
            'layer_c_performance_intelligence' => $layerC,
            'customer_intelligence_fingerprint' => $combinedFingerprint,
            'governance_separation' => [
                'advisory_business_knowledge' => CustomerIntelligenceGovernanceClass::AdvisoryBusinessKnowledge->value,
                'mandatory_business_rules' => CustomerIntelligenceGovernanceClass::MandatoryBusinessRules->value,
                'security_policies_and_permissions' => CustomerIntelligenceGovernanceClass::SecurityPoliciesAndPermissions->value,
                'verified_business_performance_data' => CustomerIntelligenceGovernanceClass::VerifiedBusinessPerformanceData->value,
                'advisory_cannot_override_security' => true,
            ],
        ];
    }
}
