<?php

namespace App\Services\Intelligence;

class FindingRulePreviewer
{
    /**
     * Generate plain-English preview for a validated configuration.
     *
     * @return array<int, array{key: string, name: string, enabled: bool, severity: string, plain_english: string, details: array}>
     */
    public function generatePreview(array $configData, ?string $currencyCode = null): array
    {
        $rules = $configData['rules'] ?? [];
        $registered = FindingMetricRegistry::getRegisteredMetrics();
        $preview = [];

        $clientId = isset($configData['client']['id']) ? (int) $configData['client']['id'] : null;
        $resolvedCurrency = $currencyCode ?? ($clientId ? \App\Support\CommerceCurrency::resolveForClient($clientId) : 'USD');
        $currencySymbol = \App\Support\CommerceCurrency::symbol($resolvedCurrency);

        foreach ($rules as $rule) {
            $name     = $rule['name'] ?? 'Unnamed Rule';
            $enabled  = (bool) ($rule['enabled'] ?? true);
            $operator = $rule['operator'] ?? 'unknown';
            $period   = (int) ($rule['period_days'] ?? 30);
            $thresh   = $rule['threshold'] ?? 0;
            $severity = ucfirst(strtolower($rule['severity'] ?? 'medium'));

            $metricALabel = $registered[$rule['metric_a']]['label'] ?? ($rule['metric_a'] ?? 'Unknown Metric A');
            $metricBLabel = isset($rule['metric_b']) ? ($registered[$rule['metric_b']]['label'] ?? $rule['metric_b']) : null;

            $lines = [];
            $lines[] = "• **Status**: " . ($enabled ? "Active / Enabled" : "Disabled (will be skipped)");
            $lines[] = "• **Evaluation Period**: Last {$period} days";

            switch ($operator) {
                case 'percentage_difference':
                    $lines[] = "• **Comparison**: {$metricALabel} vs. {$metricBLabel}";
                    $lines[] = "• **Condition**: Trigger when the percentage difference exceeds {$thresh}%";
                    break;

                case 'percentage_change':
                    $dir = (float) $thresh < 0 ? "decreases by more than " . abs($thresh) . "%" : "increases by more than {$thresh}%";
                    $lines[] = "• **Metric**: {$metricALabel}";
                    $lines[] = "• **Condition**: Trigger when value {$dir} compared to the previous {$period}-day period";
                    break;

                case 'greater_than':
                    $lines[] = "• **Metric**: {$metricALabel}";
                    $lines[] = "• **Condition**: Trigger when value is greater than {$thresh}";
                    break;

                case 'less_than':
                    $lines[] = "• **Metric**: {$metricALabel}";
                    $lines[] = "• **Condition**: Trigger when value is less than {$thresh}";
                    break;

                default:
                    $lines[] = "• **Condition**: {$operator} {$thresh}";
                    break;
            }

            $lines[] = "• **Severity**: {$severity}";

            if (! empty($rule['quality_gates'])) {
                $gates = [];
                if (isset($rule['quality_gates']['minimum_revenue'])) {
                    $gates[] = "At least {$currencySymbol}" . number_format($rule['quality_gates']['minimum_revenue'], 2) . " in revenue";
                }
                if (isset($rule['quality_gates']['minimum_sessions'])) {
                    $gates[] = "At least " . number_format($rule['quality_gates']['minimum_sessions']) . " sessions";
                }
                if (isset($rule['quality_gates']['minimum_orders'])) {
                    $gates[] = "At least " . number_format($rule['quality_gates']['minimum_orders']) . " orders";
                }

                if (! empty($gates)) {
                    $lines[] = "• **Quality Gates**: " . implode('; ', $gates) . " (skips evaluation if not met to prevent false alarms)";
                }
            }

            $preview[] = [
                'key'           => $rule['key'] ?? '',
                'name'          => $name,
                'enabled'       => $enabled,
                'severity'      => $severity,
                'plain_english' => implode("\n", $lines),
                'details'       => [
                    'metric_a'      => $metricALabel,
                    'metric_b'      => $metricBLabel,
                    'operator'      => $operator,
                    'threshold'     => $thresh,
                    'period_days'   => $period,
                    'quality_gates' => $rule['quality_gates'] ?? [],
                ],
            ];
        }

        foreach (($configData['performance_objectives'] ?? []) as $obj) {
            if (! is_array($obj)) {
                continue;
            }
            $name = $obj['name'] ?? ($obj['key'] ?? 'Unnamed Objective');
            $enabled = (bool) ($obj['enabled'] ?? false);
            $originType = $obj['origin']['type'] ?? 'operational_benchmark';
            $verStatus = $obj['origin']['verification_status'] ?? 'operational_active';
            $objType = $obj['objective_type'] ?? 'baseline_growth';

            $lines = [];
            $lines[] = '• **Status**: ' . ($enabled ? 'Active / Enabled' : "Disabled / {$verStatus}");
            $lines[] = "• **Type & Origin**: {$objType} ({$originType} / {$verStatus})";
            $lines[] = '• **Period**: ' . ($obj['measurement_period']['type'] ?? 'calendar_month');
            $lines[] = '• **Baseline**: ' . ($obj['baseline']['mode'] ?? 'prior_year_same_period');

            if (! empty($obj['commitment_alternatives'])) {
                $altLabels = array_map(
                    fn ($a) => ($a['label'] ?? $a['key'] ?? 'alt') . ' (+' . ($a['target']['value'] ?? '?') . '%)',
                    $obj['commitment_alternatives']
                );
                $modeLabel = strtoupper((string) ($obj['satisfaction_mode'] ?? 'any_of'));
                $lines[] = "• **Alternatives ({$modeLabel})**: " . implode(' OR ', $altLabels);
            } elseif (isset($obj['target']['value'])) {
                $lines[] = "• **Target**: {$obj['target']['mode']} = {$obj['target']['value']}"
                    . (! empty($obj['target']['tolerance_basis']) ? " (tolerance basis: {$obj['target']['tolerance_basis']})" : '');
            }

            if (! empty($obj['baseline_sufficiency'])) {
                $bs = $obj['baseline_sufficiency'];
                $lines[] = "• **Baseline Sufficiency**: min {$currencySymbol}" . number_format((float) ($bs['min_baseline_value'] ?? 0), 2) . ', ' . ($bs['min_coverage_days'] ?? 0) . 'd coverage';
            }

            if (! empty($obj['materiality_gates'])) {
                $mg = $obj['materiality_gates'];
                $lines[] = "• **Materiality Gates**: min delta {$currencySymbol}" . number_format((float) ($mg['min_absolute_delta_amount'] ?? 0), 2) . ', min ' . ($mg['min_current_orders'] ?? 0) . ' orders';
            }

            $preview[] = [
                'key'           => (string) ($obj['key'] ?? ''),
                'name'          => '[Objective] ' . $name,
                'enabled'       => $enabled,
                'severity'      => $verStatus === 'confirmed_contractual' ? 'Contractual' : ($verStatus === 'discussion_draft_unconfirmed' ? 'Draft' : 'Operational'),
                'plain_english' => implode("\n", $lines),
                'details'       => $obj,
            ];
        }

        return $preview;
    }

    /**
     * Convert preview array into a clean markdown string for modals and logs.
     */
    public function toMarkdown(array $configData): string
    {
        $preview = $this->generatePreview($configData);
        $output = [];

        foreach ($preview as $item) {
            $statusBadge = $item['enabled'] ? '✅ Enabled' : '⏸️ Disabled';
            $output[] = "### {$item['name']} [{$statusBadge}]\n" . $item['plain_english'];
        }

        return implode("\n\n---\n\n", $output);
    }
}
