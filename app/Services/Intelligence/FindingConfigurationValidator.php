<?php

namespace App\Services\Intelligence;

use App\Models\Client;
use JsonException;

class FindingConfigurationValidator
{
    /**
     * Validate an uploaded JSON configuration string or parsed array for a specific client.
     *
     * @return array{is_valid: bool, errors: array<string>, validated_data: ?array}
     */
    public function validate(Client $client, string|array $input): array
    {
        $errors = [];
        $warnings = [];

        // 1. Parse JSON if string
        if (is_string($input)) {
            try {
                $data = json_decode($input, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $e) {
                return [
                    'is_valid'       => false,
                    'errors'         => ['Invalid JSON format: ' . $e->getMessage()],
                    'validated_data' => null,
                ];
            }
        } else {
            $data = $input;
        }

        if (! is_array($data)) {
            return [
                'is_valid'       => false,
                'errors'         => ['Configuration must be a valid JSON object.'],
                'validated_data' => null,
            ];
        }

        // 2. Validate schema_version
        if (! isset($data['schema_version']) || ! in_array((string) $data['schema_version'], FindingConfigurationService::SUPPORTED_SCHEMA_VERSIONS, true)) {
            $errors[] = sprintf(
                'Unsupported schema version "%s". Expected one of: %s.',
                $data['schema_version'] ?? 'null',
                implode(', ', FindingConfigurationService::SUPPORTED_SCHEMA_VERSIONS)
            );
        }

        // 3. Validate client ID matches
        if (! isset($data['client']['id'])) {
            $errors[] = 'Missing required field: client.id';
        } elseif ((int) $data['client']['id'] !== (int) $client->id) {
            $errors[] = sprintf(
                'Client ID mismatch: configuration is for client ID %d, but uploading to %s (ID %d).',
                $data['client']['id'],
                $client->name,
                $client->id
            );
        }

        // 4. Security check on JSON structure
        $dangerousPattern = '/<\?php|<script|eval\s*\(|base64_decode|system\s*\(|exec\s*\(|passthru\s*\(|`|SELECT\s+.*FROM|DROP\s+TABLE/i';
        $jsonRepresentation = json_encode($data);
        if ($jsonRepresentation && preg_match($dangerousPattern, $jsonRepresentation)) {
            $errors[] = 'Security violation: configuration contains forbidden characters or executable expressions.';
            return [
                'is_valid'       => false,
                'errors'         => $errors,
                'validated_data' => null,
            ];
        }

        $schemaVersion = (string) ($data['schema_version'] ?? FindingConfigurationService::SCHEMA_VERSION_V1);

        // 5. Validate rules array
        if (! isset($data['rules']) || ! is_array($data['rules'])) {
            $errors[] = 'Field "rules" must be an array of rule objects.';
            return [
                'is_valid'       => false,
                'errors'         => $errors,
                'warnings'       => $warnings,
                'validated_data' => null,
            ];
        }

        $hasDetectorsOrObjectives = ! empty($data['opportunity_detectors']) || ! empty($data['performance_objectives']);
        if (empty($data['rules']) && ($schemaVersion === FindingConfigurationService::SCHEMA_VERSION_V1 || ! $hasDetectorsOrObjectives)) {
            $errors[] = 'At least one rule must be defined in "rules" (or define opportunity_detectors / performance_objectives in schema v2.0/v3.0).';
        }

        $availableMetrics = FindingMetricRegistry::getAvailableMetricsForClient($client);
        $availableKeys    = array_column($availableMetrics, 'key');
        $availableListStr = ! empty($availableKeys)
            ? "\nAvailable metrics for {$client->name}:\n- " . implode("\n- ", $availableKeys)
            : "\n(No metrics currently available for this client — ensure integrations are connected and metrics synced).";

        $seenRuleKeys = [];

        foreach ($data['rules'] as $idx => $rule) {
            $ruleNum = $idx + 1;
            $ruleName = isset($rule['name']) && is_string($rule['name']) ? $rule['name'] : "Rule #{$ruleNum}";

            if (! is_array($rule)) {
                $errors[] = "Rule #{$ruleNum} must be a valid JSON object.";
                continue;
            }

            // Check key
            if (empty($rule['key']) || ! is_string($rule['key'])) {
                $errors[] = "Rule \"{$ruleName}\": missing or invalid \"key\". Must be a non-empty string.";
            } elseif (! preg_match('/^[a-z0-9_-]+$/i', $rule['key'])) {
                $errors[] = "Rule \"{$ruleName}\": \"key\" [{$rule['key']}] must contain only letters, numbers, underscores, and hyphens.";
            } elseif (isset($seenRuleKeys[$rule['key']])) {
                $errors[] = "Duplicate rule key detected: \"{$rule['key']}\". Each rule key must be unique.";
            } else {
                $seenRuleKeys[$rule['key']] = true;
            }

            // Check enabled
            if (! isset($rule['enabled']) || ! is_bool($rule['enabled'])) {
                $errors[] = "Rule \"{$ruleName}\": \"enabled\" must be a boolean (true or false).";
            }

            // Check operator
            if (empty($rule['operator']) || ! in_array($rule['operator'], FindingConfigurationService::ALLOWED_OPERATORS, true)) {
                $errors[] = sprintf(
                    'Rule "%s": operator "%s" is invalid. Allowed operators: %s.',
                    $ruleName,
                    $rule['operator'] ?? 'null',
                    implode(', ', FindingConfigurationService::ALLOWED_OPERATORS)
                );
            }

            // Check severity
            if (empty($rule['severity']) || ! in_array(strtolower((string) $rule['severity']), FindingConfigurationService::ALLOWED_SEVERITIES, true)) {
                $errors[] = sprintf(
                    'Rule "%s": severity "%s" is invalid. Allowed severities: %s.',
                    $ruleName,
                    $rule['severity'] ?? 'null',
                    implode(', ', FindingConfigurationService::ALLOWED_SEVERITIES)
                );
            }

            // Check period_days
            if (! isset($rule['period_days']) || ! in_array((int) $rule['period_days'], FindingConfigurationService::ALLOWED_PERIODS, true)) {
                $errors[] = sprintf(
                    'Rule "%s": period_days "%s" is invalid. Allowed comparison periods: %s days.',
                    $ruleName,
                    $rule['period_days'] ?? 'null',
                    implode(', ', FindingConfigurationService::ALLOWED_PERIODS)
                );
            }

            // Check threshold
            if (! isset($rule['threshold']) || ! is_numeric($rule['threshold'])) {
                $errors[] = "Rule \"{$ruleName}\": \"threshold\" must be a numeric value.";
            }

            // Check metric_a
            if (empty($rule['metric_a']) || ! is_string($rule['metric_a'])) {
                $errors[] = "Rule \"{$ruleName}\": \"metric_a\" is required and must be a string.";
            } else {
                $metricA = $rule['metric_a'];
                if (! FindingMetricRegistry::hasMetric($metricA)) {
                    $errors[] = "Rule \"{$ruleName}\": metric_a \"{$metricA}\" is unknown.{$availableListStr}";
                } elseif (! FindingMetricRegistry::isMetricAvailableForClient($client, $metricA)) {
                    $errors[] = "Rule \"{$ruleName}\": metric_a \"{$metricA}\" is not available for this client.{$availableListStr}";
                }
            }

            // Check metric_b
            $operator = $rule['operator'] ?? '';
            if ($operator === 'percentage_difference') {
                if (empty($rule['metric_b']) || ! is_string($rule['metric_b'])) {
                    $errors[] = "Rule \"{$ruleName}\": operator \"percentage_difference\" requires \"metric_b\".";
                } else {
                    $metricB = $rule['metric_b'];
                    if (! FindingMetricRegistry::hasMetric($metricB)) {
                        $errors[] = "Rule \"{$ruleName}\": metric_b \"{$metricB}\" is unknown.{$availableListStr}";
                    } elseif (! FindingMetricRegistry::isMetricAvailableForClient($client, $metricB)) {
                        $errors[] = "Rule \"{$ruleName}\": metric_b \"{$metricB}\" is not available for this client.{$availableListStr}";
                    } elseif (isset($rule['metric_a']) && $rule['metric_a'] === $metricB) {
                        $errors[] = "Rule \"{$ruleName}\": metric_a and metric_b cannot be the same metric ({$metricB}).";
                    }
                }
            }

            // Check quality gates
            if (isset($rule['quality_gates'])) {
                if (! is_array($rule['quality_gates'])) {
                    $errors[] = "Rule \"{$ruleName}\": \"quality_gates\" must be an object.";
                } else {
                    $allowedGates = ['minimum_revenue', 'minimum_sessions', 'minimum_orders'];
                    foreach ($rule['quality_gates'] as $gateKey => $gateVal) {
                        if (! in_array($gateKey, $allowedGates, true)) {
                            $errors[] = sprintf(
                                'Rule "%s": unsupported quality gate "%s". Allowed gates: %s.',
                                $ruleName,
                                $gateKey,
                                implode(', ', $allowedGates)
                            );
                        } elseif (! is_numeric($gateVal) || (float) $gateVal < 0) {
                            $errors[] = "Rule \"{$ruleName}\": quality gate \"{$gateKey}\" must be a positive number.";
                        }
                    }
                }
            }
        }

        // 7. Validate opportunity_detectors if present
        if (isset($data['opportunity_detectors'])) {
            if (! is_array($data['opportunity_detectors'])) {
                $errors[] = 'The "opportunity_detectors" field must be an array.';
            } else {
                $seenDetectorKeys = [];
                foreach ($data['opportunity_detectors'] as $idx => $detector) {
                    $dNum = $idx + 1;
                    if (! is_array($detector)) {
                        $errors[] = "Opportunity detector #{$dNum} must be a valid JSON object.";
                        continue;
                    }
                    if (empty($detector['key']) || ! is_string($detector['key'])) {
                        $errors[] = "Opportunity detector #{$dNum}: missing or invalid \"key\". Must be a non-empty string.";
                    } elseif (isset($seenDetectorKeys[$detector['key']])) {
                        $errors[] = "Duplicate opportunity detector key detected: \"{$detector['key']}\".";
                    } else {
                        $seenDetectorKeys[$detector['key']] = true;
                    }

                    if (! isset($detector['enabled']) || ! is_bool($detector['enabled'])) {
                        $errors[] = "Opportunity detector #{$dNum}: \"enabled\" must be a boolean (true or false).";
                    }
                }
            }
        }

        // 8. Validate optional order_settings if present in JSON configuration
        if (isset($data['order_settings'])) {
            try {
                (new \App\Services\Configuration\ClientConfigurationManager())->validateConfig([
                    'order_settings' => $data['order_settings'],
                ]);
            } catch (\InvalidArgumentException $e) {
                $errors[] = $e->getMessage();
            }
        }

        if (isset($data['disable_builtin_detectors']) && ! is_bool($data['disable_builtin_detectors'])) {
            $errors[] = 'The "disable_builtin_detectors" field must be a boolean (true or false).';
        }

        // 9. Validate performance_objectives if present
        if (isset($data['performance_objectives'])) {
            if (! is_array($data['performance_objectives'])) {
                $errors[] = 'The "performance_objectives" field must be an array of objective definitions.';
            } else {
                $this->validatePerformanceObjectives($client, $data['performance_objectives'], $errors, $warnings);
            }
        }

        return [
            'is_valid'       => empty($errors),
            'errors'         => $errors,
            'warnings'       => $warnings,
            'validated_data' => empty($errors) ? $data : null,
        ];
    }

    /**
     * Validate schema v3.0 performance_objectives[] without hardcoding customer-specific logic.
     *
     * @param  array<int, mixed>  $objectives
     * @param  array<int, string>  $errors
     * @param  array<int, string>  $warnings
     */
    protected function validatePerformanceObjectives(Client $client, array $objectives, array &$errors, array &$warnings): void
    {
        $seenKeys = [];

        foreach ($objectives as $idx => $obj) {
            $num = $idx + 1;
            $label = is_array($obj) && ! empty($obj['name']) ? (string) $obj['name'] : "Objective #{$num}";

            if (! is_array($obj)) {
                $errors[] = "Performance objective #{$num} must be an object.";
                continue;
            }

            if (empty($obj['key']) || ! is_string($obj['key']) || ! preg_match('/^[a-z0-9_-]+$/i', $obj['key'])) {
                $errors[] = "{$label}: missing or invalid \"key\" (letters, numbers, underscores, hyphens only).";
            } elseif (isset($seenKeys[$obj['key']])) {
                $errors[] = "Duplicate performance objective key detected: \"{$obj['key']}\".";
            } else {
                $seenKeys[$obj['key']] = true;
            }

            if (! isset($obj['enabled']) || ! is_bool($obj['enabled'])) {
                $errors[] = "{$label}: \"enabled\" must be a boolean.";
            }

            $objType = $obj['objective_type'] ?? null;
            if (! is_string($objType) || ! in_array($objType, FindingConfigurationService::OBJECTIVE_TYPES, true)) {
                $errors[] = "{$label}: invalid \"objective_type\". Allowed: " . implode(', ', FindingConfigurationService::OBJECTIVE_TYPES) . '.';
            }

            // Origin & governance checks
            $origin = $obj['origin'] ?? null;
            if (! is_array($origin)) {
                $errors[] = "{$label}: missing required \"origin\" object.";
            } else {
                $originType = $origin['type'] ?? '';
                $verStatus = $origin['verification_status'] ?? '';

                if (! in_array($originType, FindingConfigurationService::ORIGIN_TYPES, true)) {
                    $errors[] = "{$label}: invalid origin.type \"{$originType}\".";
                }
                if (! in_array($verStatus, FindingConfigurationService::VERIFICATION_STATUSES, true)) {
                    $errors[] = "{$label}: invalid origin.verification_status \"{$verStatus}\".";
                }

                if (($originType === 'discussion_draft' || $verStatus === 'discussion_draft_unconfirmed') && ! empty($obj['enabled'])) {
                    $errors[] = "{$label}: unconfirmed discussion drafts cannot set enabled=true for live finding execution (keep enabled=false and run in draft_simulation mode).";
                }
                if ($originType === 'operational_benchmark' && $verStatus === 'confirmed_contractual') {
                    $errors[] = "{$label}: an operational_benchmark cannot claim verification_status \"confirmed_contractual\".";
                }
                if ($originType === 'contractual_commitment' && $verStatus === 'confirmed_contractual') {
                    if (empty($origin['agreement_reference']) || empty($origin['commencement_date'])) {
                        $errors[] = "{$label}: confirmed contractual commitments require both origin.agreement_reference and origin.commencement_date.";
                    }
                }
            }

            if (empty($obj['alignment']['strategic_goal']) || ! is_string($obj['alignment']['strategic_goal'])) {
                $errors[] = "{$label}: missing alignment.strategic_goal.";
            }

            // Metric validation & semantic constraints
            $metricKeysToCheck = [];
            $satisfactionMode = $obj['satisfaction_mode'] ?? ($objType === 'composite_commitment' ? 'any_of' : 'single');

            if ($objType === 'composite_commitment') {
                if (! in_array($satisfactionMode, ['any_of', 'all_of'], true)) {
                    $errors[] = "{$label}: composite_commitment requires satisfaction_mode \"any_of\" or \"all_of\".";
                }
                $alts = $obj['commitment_alternatives'] ?? [];
                if (! is_array($alts) || count($alts) < 2) {
                    $errors[] = "{$label}: composite_commitment requires at least 2 commitment_alternatives.";
                } else {
                    foreach ($alts as $aIdx => $alt) {
                        if (! is_array($alt) || empty($alt['key']) || empty($alt['metric_key'])) {
                            $errors[] = "{$label}: commitment_alternatives[" . ($aIdx + 1) . '] requires "key" and "metric_key".';
                            continue;
                        }
                        $metricKeysToCheck[] = ['key' => (string) $alt['metric_key'], 'in_alternative' => true, 'alt_label' => (string) ($alt['label'] ?? $alt['key'])];
                    }
                }
            } else {
                $mKey = $obj['metric']['key'] ?? null;
                if (empty($mKey) || ! is_string($mKey)) {
                    $errors[] = "{$label}: missing metric.key.";
                } else {
                    $metricKeysToCheck[] = ['key' => $mKey, 'in_alternative' => false, 'alt_label' => $mKey];
                }
            }

            $allAdditive = true;
            $allAnnualizable = true;
            foreach ($metricKeysToCheck as $mInfo) {
                $mKey = $mInfo['key'];
                if (! FindingMetricRegistry::hasMetric($mKey)) {
                    $errors[] = "{$label}: unknown metric \"{$mKey}\".";
                    $allAdditive = false;
                    $allAnnualizable = false;
                    continue;
                }

                $sem = FindingMetricRegistry::getMetricSemantics($mKey);
                if (! $sem['supports_cumulative_pacing']) {
                    $allAdditive = false;
                }
                if (! $sem['supports_annualization']) {
                    $allAnnualizable = false;
                }

                if (! FindingMetricRegistry::isMetricAvailableForClient($client, $mKey)) {
                    $msg = "{$label}: metric \"{$mKey}\" ({$mInfo['alt_label']}) is not provisioned for {$client->name} and will be reported as not_measurable.";
                    if ($mInfo['in_alternative'] && $satisfactionMode === 'any_of') {
                        $warnings[] = $msg;
                    } elseif (! empty($obj['enabled'])) {
                        $warnings[] = $msg;
                    }
                }
            }

            // Measurement period validation
            $mp = $obj['measurement_period'] ?? null;
            $mpType = is_array($mp) ? ($mp['type'] ?? '') : '';
            if (! is_array($mp) || ! in_array($mpType, FindingConfigurationService::MEASUREMENT_PERIOD_TYPES, true)) {
                $errors[] = "{$label}: invalid measurement_period.type.";
            } else {
                if ($mpType === 'engagement_window') {
                    $comm = $mp['commencement_date'] ?? ($origin['commencement_date'] ?? null);
                    if (empty($comm) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $comm)) {
                        $errors[] = "{$label}: engagement_window requires a valid YYYY-MM-DD commencement_date.";
                    }
                    $startM = (int) ($mp['measurement_start_month'] ?? 0);
                    $endM = (int) ($mp['measurement_end_month'] ?? 0);
                    $engM = (int) ($mp['engagement_months'] ?? 0);
                    if ($engM < 1 || $startM < 1 || $endM < $startM || $endM > $engM) {
                        $errors[] = "{$label}: engagement_window requires 1 <= measurement_start_month <= measurement_end_month <= engagement_months.";
                    }
                }

                if (! empty($mp['annualization']['enabled'])) {
                    if (! $allAnnualizable) {
                        $errors[] = "{$label}: annualization cannot be enabled for ratio/percentage/average metrics (CVR, AOV, friction score).";
                    }
                    $annMethod = $mp['annualization']['method'] ?? 'months_12_ratio';
                    if (! in_array($annMethod, ['months_12_ratio', 'days_365_ratio'], true)) {
                        $errors[] = "{$label}: invalid annualization method \"{$annMethod}\".";
                    }
                }
            }

            // Baseline validation
            $baseline = $obj['baseline'] ?? null;
            if (! is_array($baseline) || empty($baseline['mode']) || ! in_array($baseline['mode'], FindingConfigurationService::BASELINE_MODES, true)) {
                $errors[] = "{$label}: invalid baseline.mode.";
            } elseif (($baseline['annual_baseline_basis'] ?? null) === 'partial_ytd') {
                $errors[] = "{$label}: annual target baseline cannot be derived from a partial prior-year YTD period; use full_prior_year or fixed_amount.";
            }

            // Target & pacing semantic validation
            $target = $obj['target'] ?? null;
            if ($objType !== 'composite_commitment') {
                if (! is_array($target) || empty($target['mode']) || ! in_array($target['mode'], FindingConfigurationService::TARGET_MODES, true)) {
                    $errors[] = "{$label}: target.mode is required.";
                } elseif (! isset($target['value']) || ! is_numeric($target['value'])) {
                    $errors[] = "{$label}: numeric target.value is required.";
                } else {
                    $pacing = $target['pacing_model'] ?? 'none';
                    if (in_array($pacing, ['linear_elapsed_days', 'prior_year_seasonal_share'], true) && ! $allAdditive) {
                        $errors[] = "{$label}: cumulative revenue pacing ({$pacing}) cannot be applied to non-additive percentage/average metrics.";
                    }

                    $hasTolerances = isset($target['exceeding_threshold_pct'])
                        || isset($target['on_track_tolerance_pct'])
                        || isset($target['shortfall_threshold_pct']);
                    if ($hasTolerances) {
                        $basis = $target['tolerance_basis'] ?? null;
                        if (! is_string($basis) || ! in_array($basis, FindingConfigurationService::TOLERANCE_BASES, true)) {
                            $errors[] = "{$label}: target.tolerance_basis is required when tolerance thresholds are set. Allowed: " . implode(', ', FindingConfigurationService::TOLERANCE_BASES) . '.';
                        }
                    }
                }
            }
        }
    }
}
