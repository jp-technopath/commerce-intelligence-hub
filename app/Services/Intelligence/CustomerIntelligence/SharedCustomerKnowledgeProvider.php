<?php

declare(strict_types=1);

namespace App\Services\Intelligence\CustomerIntelligence;

use App\Enums\CustomerIntelligenceGovernanceClass;
use App\Models\Client;
use App\Models\ClientBusinessObjectiveSnapshot;
use App\Models\IntelligenceMemory;
use Illuminate\Support\Facades\Schema;

/**
 * Layer A — Shared Customer Business Intelligence & Knowledge.
 *
 * Provides a single tenant-scoped source of truth across Forge modules
 * (AIAnalyst, Findings, Recommendations, MCP), reusing Client.business_context,
 * Client.business_profile_json, customer-visible Knowledge Base entries, and
 * verified business objective headers while excluding internal Client.notes,
 * credentials, orders, and shopper PII.
 */
class SharedCustomerKnowledgeProvider
{
    /**
     * @var list<string>
     */
    public const STRUCTURED_PROFILE_FIELDS = [
        'business_model',
        'objectives',
        'priorities',
        'target_markets',
        'audience_segments',
        'terminology',
        'brand_identity',
        'tone_and_voice',
        'content_guidelines',
        'operating_procedures',
        'business_relationships',
    ];

    /**
     * @return array{
     *     _governance_class: string,
     *     _content_trust: string,
     *     shared_business_context: string|null,
     *     shared_business_profile: array<string, mixed>,
     *     structured_pillars: array<string, mixed>,
     *     knowledge_base_summary: array<string, mixed>,
     *     business_objectives_summary: array<string, mixed>,
     *     source_traceability: array<string, mixed>,
     *     layer_a_fingerprint: string
     * }
     */
    public function resolve(Client $client): array
    {
        $sharedContext = $this->sanitiseText($client->business_context);
        $rawProfile = is_array($client->business_profile_json) ? $client->business_profile_json : [];

        $structuredPillars = [];
        foreach (self::STRUCTURED_PROFILE_FIELDS as $field) {
            if (array_key_exists($field, $rawProfile)) {
                $structuredPillars[$field] = $this->sanitiseValue($rawProfile[$field]);
            }
        }

        $kbSummary = [
            'available' => false,
            'entry_count' => 0,
            'latest_updated_at' => null,
        ];
        if (Schema::hasTable('intelligence_memories')) {
            $kbQuery = IntelligenceMemory::query()->where('client_id', $client->id);
            $kbCount = (clone $kbQuery)->count();
            $kbLatest = (clone $kbQuery)->max('updated_at');
            $kbSummary = [
                'available' => $kbCount > 0,
                'entry_count' => $kbCount,
                'latest_updated_at' => $kbLatest ? (string) $kbLatest : null,
            ];
        }

        $objectivesSummary = [
            'available' => false,
            'count' => 0,
            'latest_evaluated_at' => null,
        ];
        if (Schema::hasTable('client_business_objective_snapshots')) {
            $objQuery = ClientBusinessObjectiveSnapshot::query()->where('client_id', $client->id);
            $objCount = (clone $objQuery)->count();
            $objLatest = (clone $objQuery)->max('last_verified_at');
            $objectivesSummary = [
                'available' => $objCount > 0,
                'count' => $objCount,
                'latest_evaluated_at' => $objLatest ? (string) $objLatest : null,
            ];
        }

        $sanitisedProfile = $this->sanitiseValue($rawProfile);

        $fingerprintPayload = [
            'client_id' => $client->id,
            'shared_business_context' => $sharedContext,
            'shared_business_profile' => $sanitisedProfile,
            'kb_latest_updated_at' => $kbSummary['latest_updated_at'],
            'objectives_latest_evaluated_at' => $objectivesSummary['latest_evaluated_at'],
        ];

        return [
            '_governance_class' => CustomerIntelligenceGovernanceClass::AdvisoryBusinessKnowledge->value,
            '_content_trust' => 'untrusted_customer_knowledge_data',
            'shared_business_context' => $sharedContext,
            'shared_business_profile' => is_array($sanitisedProfile) ? $sanitisedProfile : [],
            'structured_pillars' => $structuredPillars,
            'knowledge_base_summary' => $kbSummary,
            'business_objectives_summary' => $objectivesSummary,
            'source_traceability' => [
                'sources' => array_values(array_filter([
                    $sharedContext !== null ? 'clients.business_context' : null,
                    $rawProfile !== [] ? 'clients.business_profile_json' : null,
                    $kbSummary['available'] ? 'intelligence_memories' : null,
                    $objectivesSummary['available'] ? 'client_business_objective_snapshots' : null,
                ])),
                'client_updated_at' => $client->updated_at?->toIso8601String(),
                'notes_and_pii_excluded' => true,
            ],
            'layer_a_fingerprint' => hash('sha256', json_encode($fingerprintPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}'),
        ];
    }

    private function sanitiseValue(mixed $value): mixed
    {
        if (is_string($value)) {
            return $this->sanitiseText($value);
        }

        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                $cleanKey = is_string($k) ? ($this->sanitiseText($k) ?? '') : $k;
                $out[$cleanKey] = $this->sanitiseValue($v);
            }

            return $out;
        }

        return $value;
    }

    private function sanitiseText(?string $value): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        return (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $value);
    }
}
