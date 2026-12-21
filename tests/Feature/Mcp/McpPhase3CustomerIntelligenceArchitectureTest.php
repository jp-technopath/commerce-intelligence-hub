<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Enums\CustomerIntelligenceGovernanceClass;
use App\Enums\FindingCategory;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\ClientMcpConfiguration;
use App\Models\CommerceMetric;
use App\Models\Finding;
use App\Models\Integration;
use App\Models\User;
use App\Services\Intelligence\CustomerIntelligence\Contracts\PlatformRuleProviderInterface;
use App\Services\Intelligence\CustomerIntelligence\CustomerIntelligenceService;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class McpPhase3CustomerIntelligenceArchitectureTest extends TestCase
{
    use RefreshDatabase;

    public function test_shared_customer_intelligence_layers_reuse_single_source_of_truth_and_support_pluggable_platforms(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $actor = User::factory()->create(['email' => 'architect@technopath.co']);

        $client = Client::create([
            'name' => 'Transparts Warehouse',
            'slug' => 'transpart',
            'platform_type' => 'Adobe Commerce',
            'status' => ClientStatus::Active->value,
            'is_internal' => false,
            'mcp_enabled' => true,
            'mcp_pilot_approved' => true,
            'notes' => 'CONFIDENTIAL INTERNAL BILLING MARGIN NOTE',
            'business_context' => 'Heavy-duty transmission parts specialist.',
            'business_profile_json' => [
                'business_model' => 'B2B & wholesale drivetrain distributor',
                'target_markets' => ['Independent transmission rebuilders', 'Fleet maintenance shops'],
                'tone_and_voice' => 'Technical, accurate, zero speculation',
            ],
        ]);

        Integration::create([
            'client_id' => $client->id,
            'integration_type' => IntegrationType::AdobeCommerce,
            'status' => IntegrationStatus::Active,
            'last_sync_at' => now()->subMinutes(15),
        ]);

        Integration::create([
            'client_id' => $client->id,
            'integration_type' => IntegrationType::GA4,
            'status' => IntegrationStatus::Active,
            'last_sync_at' => now()->subHour(),
        ]);

        CommerceMetric::create([
            'client_id' => $client->id,
            'date' => now()->toDateString(),
            'revenue' => 12500.00,
            'orders_count' => 30,
        ]);

        Finding::create([
            'client_id' => $client->id,
            'title' => 'Torque Converter PDP Dropoff',
            'finding_type' => 'behavioral_friction',
            'finding_category' => FindingCategory::Behavioral->value,
            'severity' => FindingSeverity::Medium->value,
            'status' => FindingStatus::New->value,
        ]);

        $validated = (new McpCatalogRuleValidator())->validateConfiguration([
            'knowledge' => ['fitment_guidance' => 'Never invent fitment years.'],
            'rules' => [
                'technical_fact_rules' => ['block_on_unverified_tokens' => true],
            ],
            'policy' => [
                'read_only_mode' => true,
                'allowed_store_views' => ['default'],
            ],
        ], allowPolicyOverrides: true);

        ClientMcpConfiguration::create([
            'client_id' => $client->id,
            'version' => 1,
            'schema_version' => '1.1',
            'status' => ClientMcpConfiguration::STATUS_ACTIVE,
            'knowledge_json' => $validated['knowledge'],
            'rules_json' => $validated['rules'],
            'policy_json' => $validated['policy'],
            'created_by' => $actor->id,
            'activated_by' => $actor->id,
            'activated_at' => now(),
        ]);

        $service = new CustomerIntelligenceService();
        $magentoEnvelope = $service->resolveEnvelope($client, 'adobe_commerce');

        // Layer A: Reuses shared knowledge cleanly and NEVER exposes internal notes.
        $this->assertSame(
            CustomerIntelligenceGovernanceClass::AdvisoryBusinessKnowledge->value,
            $magentoEnvelope['layer_a_shared_business_knowledge']['_governance_class'],
        );
        $this->assertSame(
            'Heavy-duty transmission parts specialist.',
            $magentoEnvelope['layer_a_shared_business_knowledge']['shared_business_context'],
        );
        $this->assertSame(
            'B2B & wholesale drivetrain distributor',
            $magentoEnvelope['layer_a_shared_business_knowledge']['structured_pillars']['business_model'],
        );
        $this->assertStringNotContainsString('CONFIDENTIAL INTERNAL BILLING MARGIN NOTE', json_encode($magentoEnvelope) ?: '');

        // Layer B: Magento platform rules & security policy governance classes.
        $this->assertSame(
            CustomerIntelligenceGovernanceClass::MandatoryBusinessRules->value,
            $magentoEnvelope['layer_b_platform_rules_and_policy']['governance_classes']['rules'],
        );
        $this->assertSame(
            CustomerIntelligenceGovernanceClass::SecurityPoliciesAndPermissions->value,
            $magentoEnvelope['layer_b_platform_rules_and_policy']['governance_classes']['policy'],
        );

        // Layer C: Non-PII performance intelligence capability manifest & Business Context Graph contract.
        $layerC = $magentoEnvelope['layer_c_performance_intelligence'];
        $this->assertTrue($layerC['mcp_analytics_tools_deferred']);
        $this->assertFalse($layerC['pii_and_unrestricted_orders_exposed']);
        $this->assertTrue($layerC['sources']['commerce_sales']['connected']);
        $this->assertTrue($layerC['sources']['ga4_analytics']['connected']);
        $this->assertSame(1, $layerC['sources']['forge_findings']['open_findings_count']);
        $this->assertArrayHasKey('business_context_graph_manifest', $layerC);

        // Extensibility check: Pluggable Shopify platform provider consumes exact same Layer A fingerprint.
        $service->registerPlatformProvider(new class implements PlatformRuleProviderInterface {
            public function platformKey(): string
            {
                return 'shopify';
            }

            public function resolvePlatformContext(Client $client): array
            {
                return [
                    'platform' => 'shopify',
                    'schema_version' => '1.0',
                    'configuration_version' => 1,
                    'config_hash' => 'shopify-mock-hash',
                    'activated_at' => null,
                    'platform_knowledge' => ['handles' => 'Use clean kebab-case handles'],
                    'rules' => ['max_title_length' => 255],
                    'policy' => ['writes_enabled' => false],
                    'governance_classes' => [
                        'platform_knowledge' => CustomerIntelligenceGovernanceClass::AdvisoryBusinessKnowledge->value,
                        'rules' => CustomerIntelligenceGovernanceClass::MandatoryBusinessRules->value,
                        'policy' => CustomerIntelligenceGovernanceClass::SecurityPoliciesAndPermissions->value,
                    ],
                    'layer_b_fingerprint' => hash('sha256', 'shopify-v1'),
                ];
            }
        });

        $shopifyEnvelope = $service->resolveEnvelope($client, 'shopify');
        $this->assertSame(
            $magentoEnvelope['layer_a_shared_business_knowledge']['layer_a_fingerprint'],
            $shopifyEnvelope['layer_a_shared_business_knowledge']['layer_a_fingerprint'],
        );
        $this->assertNotSame(
            $magentoEnvelope['customer_intelligence_fingerprint'],
            $shopifyEnvelope['customer_intelligence_fingerprint'],
        );
    }
}
