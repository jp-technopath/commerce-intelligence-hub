<?php

namespace App\Enums;

enum ImpactNature: string
{
    case ObservedSpendingDecline                = 'observed_spending_decline';
    case HistoricalReorderValue                 = 'historical_reorder_value';
    case HistoricalPurchasingEpisodeBenchmark   = 'historical_purchasing_episode_benchmark';
    case ModeledOpportunity                     = 'modeled_opportunity';
    case VerifiedFinancialLoss                  = 'verified_financial_loss';
    case DirectionalOpportunity                 = 'directional_opportunity';
    case ObservedGrowthAboveBaseline            = 'observed_growth_above_baseline';
    case TargetShortfall                        = 'target_shortfall';

    public function label(): string
    {
        return match ($this) {
            self::ObservedSpendingDecline              => 'Observed Spending Decline',
            self::HistoricalReorderValue               => 'Historical Reorder Value',
            self::HistoricalPurchasingEpisodeBenchmark => 'Historical Purchasing-Episode Benchmark',
            self::ModeledOpportunity                   => 'Modeled Incremental Opportunity',
            self::VerifiedFinancialLoss                => 'Verified Financial Loss',
            self::DirectionalOpportunity               => 'Directional Opportunity',
            self::ObservedGrowthAboveBaseline          => 'Observed Growth Above Baseline',
            self::TargetShortfall                      => 'Target Shortfall',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::ObservedSpendingDecline              => 'Observed drop in historical quarterly spend run-rate; reflects purchasing velocity risk, not realized loss.',
            self::HistoricalReorderValue               => 'Historical average order value or replenishment basket size; benchmark for outreach, not guaranteed revenue.',
            self::HistoricalPurchasingEpisodeBenchmark => 'Historical purchasing-episode benchmark; models single reactivation basket size without assuming guaranteed or forecast revenue.',
            self::ModeledOpportunity                   => 'Statistically modeled revenue recapture potential based on historical replenishment probabilities.',
            self::VerifiedFinancialLoss                => 'Confirmed financial deficit resulting from formal contract cancellation or account termination.',
            self::DirectionalOpportunity               => 'Directional indicator of commercial potential where precise order history is limited.',
            self::ObservedGrowthAboveBaseline          => 'Verified qualified net revenue increase above configured baseline; reflects realized storewide performance and does not imply causal attribution without independent attribution evidence.',
            self::TargetShortfall                      => 'Observed gap relative to a configured business or paced target; represents target variance, not automatically lost or at-risk revenue.',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::ObservedSpendingDecline              => 'danger',
            self::HistoricalReorderValue               => 'info',
            self::HistoricalPurchasingEpisodeBenchmark => 'info',
            self::ModeledOpportunity                   => 'success',
            self::VerifiedFinancialLoss                => 'danger',
            self::DirectionalOpportunity               => 'gray',
            self::ObservedGrowthAboveBaseline          => 'success',
            self::TargetShortfall                      => 'warning',
        };
    }
}
