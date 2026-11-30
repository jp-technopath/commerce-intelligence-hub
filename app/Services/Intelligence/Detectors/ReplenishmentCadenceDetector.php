<?php

namespace App\Services\Intelligence\Detectors;

use App\Enums\FindingCategory;
use App\Enums\FindingPillar;
use App\Enums\FindingSeverity;
use App\Models\Client;
use App\Models\CommerceCustomerPurchaseFact;
use App\Services\Intelligence\Contracts\OpportunityDetectorInterface;
use App\Services\Intelligence\CustomerPurchaseAnalysisService;
use App\Services\Intelligence\DTOs\OpportunityFindingData;
use App\Support\CommerceCurrency;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class ReplenishmentCadenceDetector implements OpportunityDetectorInterface
{
    public const KEY = 'opportunity.replenishment_cadence';
    public const VERSION = '2.0.0';

    public function key(): string
    {
        return self::KEY;
    }

    public function version(): string
    {
        return self::VERSION;
    }

    public function name(): string
    {
        return 'Repeat Purchasing & Replenishment';
    }

    public function pillar(): FindingPillar
    {
        return FindingPillar::GrowthOpportunity;
    }

    public function category(): FindingCategory
    {
        return FindingCategory::Customer;
    }

    public function requiredDataCapabilities(): array
    {
        return ['commerce_customer_facts', 'commerce_orders'];
    }

    public function isSupportedForClient(Client $client): bool
    {
        $factCount = CommerceCustomerPurchaseFact::where('client_id', $client->id)->count();
        return $factCount >= 20;
    }

    public function detect(Client $client, array $config, CustomerPurchaseAnalysisService $analysisService): Collection
    {
        $enabled = $config['enabled'] ?? true;
        if (! $enabled || ! $this->isSupportedForClient($client)) {
            return collect();
        }

        $thresholds = $config['thresholds'] ?? [];
        $leadWindowDays = (int) ($thresholds['lead_window_days'] ?? 5);
        $lagWindowDays = (int) ($thresholds['lag_window_days'] ?? 15);
        $maxCv = (float) ($thresholds['max_variance_cv'] ?? 0.50);
        $minOrderCount = (int) ($config['min_order_count'] ?? 3);
        $targetRole = $config['default_owner_role'] ?? 'growth_marketer';

        $baselines = $analysisService->getDerivedClientBaselines($client);
        if (! $baselines['has_data'] || empty($baselines['historical_coverage']['is_verified'])) {
            return collect();
        }

        // Enforce verified historical baseline depth (default 30 days for account replenishment cadence)
        $minClientHistoryDays = (int) ($thresholds['min_client_history_days'] ?? 30);
        $clientHistoryDepth = (int) ($baselines['history_depth_days'] ?? 0);
        if ($clientHistoryDepth < $minClientHistoryDays) {
            return collect();
        }

        // Candidates: repeat customers with order_count >= minOrderCount
        $candidateFacts = CommerceCustomerPurchaseFact::where('client_id', $client->id)
            ->where('lifetime_valid_order_count', '>=', $minOrderCount)
            ->orderByDesc('lifetime_net_revenue')
            ->get();

        $referenceDate = $client->timezone ? Carbon::now($client->timezone) : Carbon::now();
        $findings = collect();

        foreach ($candidateFacts as $fact) {
            $profile = $analysisService->getCustomerAccountProfile($client, $fact->customer_identity_hash, $referenceDate);
            if (! $profile) {
                continue;
            }

            $cadence = $profile['cadence'];
            if (! $cadence['has_cadence'] || $cadence['variance_cv'] === null) {
                continue;
            }

            // Regularity gate: only regular consumable purchasers qualify for precise replenishment
            if ($cadence['variance_cv'] > $maxCv) {
                continue; // Too irregular for cadence-based replenishment
            }

            $medianInterval = (int) $cadence['median_interval_days'];
            $daysSinceLastOrder = $profile['days_since_last_order'];

            // Expected cycle window: [medianInterval - leadWindowDays, medianInterval + lagWindowDays]
            $minEligibleDays = max(1, $medianInterval - $leadWindowDays);
            $maxEligibleDays = $medianInterval + $lagWindowDays;

            if ($daysSinceLastOrder < $minEligibleDays || $daysSinceLastOrder > $maxEligibleDays) {
                continue;
            }

            $daysDelta = $daysSinceLastOrder - $medianInterval;
            $statusText = $daysDelta >= 0 ? "due (+{$daysDelta}d)" : "approaching in " . abs($daysDelta) . 'd';

            $identityConf = $profile['identity_confidence'];
            $confidenceScore = match ($identityConf) {
                'verified_account' => 0.92,
                'stable_hash'      => 0.85,
                default            => 0.50,
            };

            $currency = CommerceCurrency::resolveForClient($client->id);
            $sym = CommerceCurrency::symbol($currency);
            $aov = $profile['historical_aov'];
            $lifetimeSpend = $profile['lifetime_spend'];
            $accountShortHash = substr($fact->customer_identity_hash, 0, 8);
            $accountLabel = $profile['is_registered'] ? "Registered Account #{$accountShortHash}" : "Wholesale Account #{$accountShortHash}";

            $priority = min(100.0, round(
                40.0
                + ($lifetimeSpend >= $baselines['spend_percentiles']['p80'] ? 25.0 : 10.0)
                + (abs($daysDelta) <= 3 ? 15.0 : 5.0)
                + ($confidenceScore * 20.0),
                1
            ));

            $title = "Recurring Reorder Cadence Opportunity: {$accountLabel} ({$statusText})";
            $description = "Account {$accountLabel} is a regular repeat buyer (median order-header interval: {$medianInterval}d, cv: {$cadence['variance_cv']}). Last ordered {$daysSinceLastOrder} days ago. Order-header cadence indicates an expected reorder window at historical AOV of {$sym}{$aov} (product-level consumption not verified).";

            $action = "Trigger timely account reorder check-in or reminder aligned with this buyer's recurring order interval; review past order history before referencing specific products.";

            $findings->push(new OpportunityFindingData(
                detectorKey: self::KEY,
                title: $title,
                description: $description,
                pillar: $this->pillar(),
                category: $this->category(),
                severity: FindingSeverity::Medium,
                confidenceScore: $confidenceScore,
                priorityScore: $priority,
                targetRole: $targetRole,
                accountIdentityHash: $fact->customer_identity_hash,
                accountLabel: $accountLabel,
                identityConfidence: $identityConf,
                estimatedRevenueImpact: round($aov, 2),
                impactNature: 'historical_reorder_value',
                impactAssumptions: [
                    'model_type'                  => 'historical_reorder_value',
                    'currency'                    => $currency,
                    'cadence_basis'               => 'account_level_order_headers',
                    'has_product_level_evidence'  => false,
                    'detector_version'            => self::VERSION,
                    'evaluated_at'                => $referenceDate->toIso8601String(),
                    'cadence_threshold_days'      => $medianInterval,
                    'effective_min_dormancy'      => $medianInterval,
                    'days_since_last_purchase'    => $daysSinceLastOrder,
                    'days_overdue'                => max(0, $daysDelta),
                    'historical_aov'              => $aov,
                    'median_interval_days'        => $medianInterval,
                    'variance_cv'                 => $cadence['variance_cv'],
                    'days_since_last_order'       => $daysSinceLastOrder,
                    'lead_window_days'            => $leadWindowDays,
                    'lag_window_days'             => $lagWindowDays,
                    'is_guaranteed'               => false,
                    'is_incremental_pipeline'     => false,
                    'explanation'                 => "Opportunity models timely account-level reorder based on recurring order-header purchasing intervals at verified historical AOV of {$sym}{$aov} (product-level SKU consumption not verified).",
                ],
                evidence: [
                    'detector_version'           => self::VERSION,
                    'currency'                   => $currency,
                    'evaluated_at'               => $referenceDate->toIso8601String(),
                    'cadence_basis'              => 'account_level_order_headers',
                    'has_product_level_evidence' => false,
                    'cadence_threshold_days'     => $medianInterval,
                    'effective_min_dormancy'     => $medianInterval,
                    'days_since_last_purchase'   => $daysSinceLastOrder,
                    'days_overdue'               => max(0, $daysDelta),
                    'account_identity_hash'      => $fact->customer_identity_hash,
                    'canonical_account_id'       => $fact->canonical_account_id,
                    'is_registered'              => $profile['is_registered'],
                    'order_count'                => $profile['order_count'],
                    'latest_order_at'            => $profile['latest_order_at'],
                    'median_interval_days'       => $medianInterval,
                    'variance_cv'                => $cadence['variance_cv'],
                    'regularity'                 => $cadence['regularity'],
                    'days_since_last_order'      => $daysSinceLastOrder,
                    'days_overdue_or_lead'       => $daysDelta,
                    'historical_aov'             => $aov,
                    'lifetime_spend'             => $lifetimeSpend,
                ],
                metadata: [
                    'client_id'        => $client->id,
                    'detector'         => self::KEY,
                    'effective_config' => $config,
                ],
                recommendedAction: $action,
            ));
        }

        return $findings;
    }
}
