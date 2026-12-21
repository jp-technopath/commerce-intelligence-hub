<?php

declare(strict_types=1);

namespace App\Services\Intelligence\CustomerIntelligence;

use App\Enums\CustomerIntelligenceGovernanceClass;
use App\Enums\FindingStatus;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\CommerceMetric;
use App\Models\Finding;
use App\Models\Integration;
use App\Services\Intelligence\CustomerIntelligence\Contracts\PerformanceIntelligenceSourceInterface;
use Illuminate\Support\Facades\Schema;

/**
 * Layer C — Verified Business Performance Intelligence Capability Registry.
 *
 * Exposes non-PII capability & freshness metadata across Forge's verified telemetry
 * sources (Commerce, GA4, Microsoft Clarity, Klaviyo, New Relic, Findings) and
 * defines the extensible Business Context Graph manifest contract without
 * introducing analytics MCP tools, graph databases, or vector infrastructure.
 */
class PerformanceIntelligenceRegistry
{
    /**
     * @var array<string, PerformanceIntelligenceSourceInterface>
     */
    private array $customSources = [];

    public function registerSource(PerformanceIntelligenceSourceInterface $source): void
    {
        $this->customSources[$source->sourceKey()] = $source;
    }

    /**
     * @return array<string, mixed>
     */
    public function describeForClient(Client $client): array
    {
        $integrations = Schema::hasTable('integrations')
            ? Integration::query()
                ->where('client_id', $client->id)
                ->get(['id', 'integration_type', 'status', 'last_sync_at'])
                ->keyBy(static fn (Integration $i): string => $i->integration_type instanceof IntegrationType ? $i->integration_type->value : (string) $i->integration_type)
            : collect();

        $latestMetricDate = Schema::hasTable('commerce_metrics')
            ? CommerceMetric::query()->where('client_id', $client->id)->max('date')
            : null;

        $openCustomerFindings = 0;
        if (Schema::hasTable('findings')) {
            $openCustomerFindings = Finding::query()
                ->where('client_id', $client->id)
                ->whereNotIn('status', [FindingStatus::Resolved->value, FindingStatus::Dismissed->value])
                ->count();
        }

        $buildIntegrationDescriptor = static function (?Integration $integration, string $domain): array {
            $status = $integration?->status instanceof IntegrationStatus
                ? $integration->status->value
                : ($integration?->status ? (string) $integration->status : 'not_connected');

            return [
                'connected' => $integration !== null && $status === IntegrationStatus::Active->value,
                'status' => $status,
                'domain' => $domain,
                'last_sync_at' => $integration?->last_sync_at?->toIso8601String(),
                'mcp_analytics_tools_enabled' => false,
            ];
        };

        $sources = [
            'commerce_sales' => array_merge(
                $buildIntegrationDescriptor($integrations->get(IntegrationType::AdobeCommerce->value) ?? $integrations->get(IntegrationType::Shopify->value), 'commerce_sales_and_catalog'),
                ['latest_metric_date' => $latestMetricDate ? (string) $latestMetricDate : null]
            ),
            'ga4_analytics' => $buildIntegrationDescriptor($integrations->get(IntegrationType::GA4->value), 'web_analytics'),
            'clarity_behavioral' => $buildIntegrationDescriptor($integrations->get(IntegrationType::Clarity->value), 'behavioral_ux'),
            'klaviyo_marketing' => $buildIntegrationDescriptor($integrations->get(IntegrationType::Klaviyo->value), 'email_marketing'),
            'new_relic_technical_health' => $buildIntegrationDescriptor($integrations->get(IntegrationType::NewRelic->value), 'technical_health'),
            'forge_findings' => [
                'connected' => Schema::hasTable('findings'),
                'domain' => 'findings_and_opportunities',
                'open_findings_count' => $openCustomerFindings,
                'mcp_analytics_tools_enabled' => false,
            ],
        ];

        foreach ($this->customSources as $key => $source) {
            $sources[$key] = $source->describeCapability($client);
        }

        return [
            '_governance_class' => CustomerIntelligenceGovernanceClass::VerifiedBusinessPerformanceData->value,
            'mcp_analytics_tools_deferred' => true,
            'pii_and_unrestricted_orders_exposed' => false,
            'sources' => $sources,
            'business_context_graph_manifest' => $this->businessContextGraphManifest($client),
        ];
    }

    /**
     * Architectural contract for connecting goals, products, performance metrics,
     * findings, projects, and customer knowledge using relational Forge tables.
     *
     * @return array<string, mixed>
     */
    public function businessContextGraphManifest(Client $client): array
    {
        return [
            'client_id' => $client->id,
            'backing_store' => 'forge_relational_mysql',
            'nodes' => [
                'customer_knowledge' => ['clients.business_context', 'clients.business_profile_json', 'intelligence_memories'],
                'business_goals' => ['client_business_objective_snapshots'],
                'platform_rules' => ['client_mcp_configurations'],
                'commerce_products' => ['mcp_content_proposals', 'magento_catalog_read_service'],
                'performance_metrics' => ['commerce_metrics', 'behavioral_metrics', 'performance_metrics', 'email_marketing_metrics'],
                'findings_and_tasks' => ['findings', 'projects', 'pm_work_items'],
            ],
            'edges' => [
                ['from' => 'customer_knowledge', 'relation' => 'guides', 'to' => 'commerce_products'],
                ['from' => 'platform_rules', 'relation' => 'governs', 'to' => 'commerce_products'],
                ['from' => 'performance_metrics', 'relation' => 'triggers', 'to' => 'findings_and_tasks'],
                ['from' => 'findings_and_tasks', 'relation' => 'aligns_with', 'to' => 'business_goals'],
            ],
        ];
    }
}
