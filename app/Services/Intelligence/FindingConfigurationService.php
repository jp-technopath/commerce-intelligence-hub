<?php

namespace App\Services\Intelligence;

use App\Models\Client;
use ZipArchive;

class FindingConfigurationService
{
    public const SCHEMA_VERSION_V1 = '1.0';
    public const SCHEMA_VERSION_V2 = '2.0';
    public const SCHEMA_VERSION_V3 = '3.0';
    public const SCHEMA_VERSION    = self::SCHEMA_VERSION_V3;

    public const SUPPORTED_SCHEMA_VERSIONS = [
        self::SCHEMA_VERSION_V1,
        self::SCHEMA_VERSION_V2,
        self::SCHEMA_VERSION_V3,
    ];

    public const OBJECTIVE_TYPES = [
        'baseline_growth',
        'target_progress',
        'sustained_milestone',
        'composite_commitment',
    ];

    public const ORIGIN_TYPES = [
        'operational_benchmark',
        'contractual_commitment',
        'discussion_draft',
    ];

    public const VERIFICATION_STATUSES = [
        'operational_active',
        'confirmed_contractual',
        'discussion_draft_unconfirmed',
    ];

    public const MEASUREMENT_PERIOD_TYPES = [
        'calendar_month',
        'calendar_quarter',
        'calendar_year_ytd',
        'rolling_days',
        'engagement_window',
    ];

    public const BASELINE_MODES = [
        'prior_year_same_period',
        'preceding_equivalent_period',
        'pre_commencement_complete_calendar_months',
        'fixed_amount',
    ];

    public const TARGET_MODES = [
        'percentage_lift_over_baseline',
        'absolute_amount',
        'period_run_rate',
    ];

    public const TOLERANCE_BASES = [
        'paced_target_ratio',
        'full_target_ratio',
        'baseline_growth_pct_points',
    ];

    public const ALLOWED_OPERATORS = [
        'greater_than',
        'less_than',
        'percentage_change',
        'percentage_difference',
    ];

    public const ALLOWED_SEVERITIES = [
        'low',
        'medium',
        'high',
        'critical',
    ];

    public const ALLOWED_PERIODS = [
        7,
        14,
        30,
        60,
        90,
    ];

    /**
     * Generate the findings configuration template for a client.
     */
    public function generateTemplate(Client $client): array
    {
        $availableMetrics = FindingMetricRegistry::getAvailableMetricsForClient($client);

        // Check if client has both GA4 email and Klaviyo to provide the attribution rule
        $hasGa4Email = collect($availableMetrics)->contains('key', 'ga4.email_revenue');
        $hasKlaviyo  = collect($availableMetrics)->contains('key', 'klaviyo.attributed_revenue');

        $rules = [];
        if ($hasGa4Email && $hasKlaviyo) {
            $rules[] = [
                'key'           => 'ga4_klaviyo_attribution_variance',
                'name'          => 'GA4 vs Klaviyo Attribution Variance',
                'enabled'       => true,
                'metric_a'      => 'ga4.email_revenue',
                'metric_b'      => 'klaviyo.attributed_revenue',
                'operator'      => 'percentage_difference',
                'threshold'     => 10,
                'period_days'   => 30,
                'quality_gates' => [
                    'minimum_revenue' => 1000,
                ],
                'severity'      => 'high',
            ];
        } elseif (! empty($availableMetrics)) {
            // Provide a starter rule with the first available metric
            $firstMetric = $availableMetrics[0]['key'];
            $rules[] = [
                'key'           => 'metric_period_drop_alert',
                'name'          => 'Period Over Period Metric Drop Alert',
                'enabled'       => true,
                'metric_a'      => $firstMetric,
                'operator'      => 'percentage_change',
                'threshold'     => -15,
                'period_days'   => 14,
                'quality_gates' => [
                    'minimum_revenue' => 500,
                ],
                'severity'      => 'medium',
            ];
        }

        $opportunityDefaults = array_values(config('intelligence.opportunity_defaults', []));
        $monitoringConfig = is_array($client->monitoring_config) ? $client->monitoring_config : [];

        return [
            '$schema'                   => './finding-rules.schema.json',
            'schema_version'            => self::SCHEMA_VERSION_V3,
            'client'                    => [
                'id'   => $client->id,
                'name' => $client->name,
            ],
            'available_metrics'         => $availableMetrics,
            'allowed_operators'         => self::ALLOWED_OPERATORS,
            'allowed_severities'        => self::ALLOWED_SEVERITIES,
            'allowed_periods'           => self::ALLOWED_PERIODS,
            'disable_builtin_detectors' => (bool) ($monitoringConfig['disable_builtin_detectors'] ?? false),
            'rules'                     => $rules,
            'opportunity_detectors'     => $opportunityDefaults,
            'performance_objectives'    => [],
            '_instructions'             => 'Only use metrics listed in available_metrics (or declared contractual metrics in composite_commitment alternatives). In performance_objectives, configure declarative baselines, targets, measurement periods, materiality gates, and positive/negative finding emission rules without hardcoding customer logic.',
        ];
    }

    /**
     * Build a non-destructive v3.0 configuration JSON for an existing client, preserving
     * existing rules, opportunity detectors, order_settings, and disable_builtin_detectors.
     *
     * @param  array<int, array<string, mixed>>  $performanceObjectives
     * @return array<string, mixed>
     */
    public function buildNonDestructiveV3Upgrade(Client $client, array $performanceObjectives = [], ?array $baseConfig = null): array
    {
        $activeConfig = \App\Models\ClientFindingConfiguration::forClient($client->id)
            ->active()
            ->orderByDesc('version')
            ->first();

        $existing = is_array($baseConfig)
            ? $baseConfig
            : (is_array($activeConfig?->configuration_json) ? $activeConfig->configuration_json : []);

        $monitoringConfig = is_array($client->monitoring_config) ? $client->monitoring_config : [];
        $availableMetrics = FindingMetricRegistry::getAvailableMetricsForClient($client);

        $merged = $existing;
        $merged['$schema'] = $existing['$schema'] ?? './finding-rules.schema.json';
        $merged['schema_version'] = self::SCHEMA_VERSION_V3;
        $merged['client'] = [
            'id'   => $client->id,
            'name' => $client->name,
        ];
        $merged['available_metrics'] = $availableMetrics;
        $merged['allowed_operators'] = $existing['allowed_operators'] ?? self::ALLOWED_OPERATORS;
        $merged['allowed_severities'] = $existing['allowed_severities'] ?? self::ALLOWED_SEVERITIES;
        $merged['allowed_periods'] = $existing['allowed_periods'] ?? self::ALLOWED_PERIODS;

        // Preserve disable_builtin_detectors from existing config or client monitoring_config
        if (array_key_exists('disable_builtin_detectors', $existing)) {
            $merged['disable_builtin_detectors'] = (bool) $existing['disable_builtin_detectors'];
        } elseif (array_key_exists('disable_builtin_detectors', $monitoringConfig)) {
            $merged['disable_builtin_detectors'] = (bool) $monitoringConfig['disable_builtin_detectors'];
        }

        // Preserve existing rules untouched
        $merged['rules'] = array_values(is_array($existing['rules'] ?? null) ? $existing['rules'] : []);

        // Preserve existing opportunity_detectors overrides/enabled states if already set, else materialize defaults
        if (isset($existing['opportunity_detectors']) && is_array($existing['opportunity_detectors'])) {
            $merged['opportunity_detectors'] = array_values($existing['opportunity_detectors']);
        } else {
            $merged['opportunity_detectors'] = array_values(config('intelligence.opportunity_defaults', []));
        }

        // Preserve existing order_settings when defined on config or client monitoring_config (excluding identity_hmac_key)
        if (! isset($merged['order_settings']) && ! empty($monitoringConfig['order_settings'])) {
            $merged['order_settings'] = $monitoringConfig['order_settings'];
        }

        if (! empty($performanceObjectives)) {
            $byKey = [];
            foreach (($existing['performance_objectives'] ?? []) as $obj) {
                if (is_array($obj) && ! empty($obj['key'])) {
                    $byKey[$obj['key']] = $obj;
                }
            }
            foreach ($performanceObjectives as $obj) {
                if (is_array($obj) && ! empty($obj['key'])) {
                    $byKey[$obj['key']] = $obj;
                }
            }
            $merged['performance_objectives'] = array_values($byKey);
        } elseif (! isset($merged['performance_objectives'])) {
            $merged['performance_objectives'] = [];
        }

        return $merged;
    }

    /**
     * Compute a structured diff summary between before and after configuration JSON payloads
     * to prove non-destructive preservation of existing rules, detectors, and settings.
     *
     * @return array<string, mixed>
     */
    public function diffConfigurations(array $before, array $after): array
    {
        $beforeRules = collect($before['rules'] ?? [])->keyBy('key');
        $afterRules = collect($after['rules'] ?? [])->keyBy('key');

        $beforeDet = collect($before['opportunity_detectors'] ?? [])->keyBy('key');
        $afterDet = collect($after['opportunity_detectors'] ?? [])->keyBy('key');

        $beforeObj = collect($before['performance_objectives'] ?? [])->keyBy('key');
        $afterObj = collect($after['performance_objectives'] ?? [])->keyBy('key');

        $rulesPreserved = $beforeRules->every(fn ($r, $k) => $afterRules->has($k) && $afterRules->get($k) == $r);
        $detectorsPreserved = $beforeDet->every(fn ($d, $k) => $afterDet->has($k) && $afterDet->get($k) == $d);
        $builtinSettingPreserved = ($before['disable_builtin_detectors'] ?? null) === ($after['disable_builtin_detectors'] ?? null);
        $orderSettingsPreserved = ($before['order_settings'] ?? null) === ($after['order_settings'] ?? null);

        return [
            'schema_version_change'     => ($before['schema_version'] ?? null) . ' -> ' . ($after['schema_version'] ?? null),
            'rules_preserved_intact'    => $rulesPreserved,
            'detectors_preserved_intact'=> $detectorsPreserved,
            'disable_builtin_preserved' => $builtinSettingPreserved,
            'order_settings_preserved'  => $orderSettingsPreserved,
            'rules_removed'             => $beforeRules->keys()->diff($afterRules->keys())->values()->all(),
            'rules_added'               => $afterRules->keys()->diff($beforeRules->keys())->values()->all(),
            'detectors_removed'         => $beforeDet->keys()->diff($afterDet->keys())->values()->all(),
            'objectives_added'          => $afterObj->keys()->diff($beforeObj->keys())->values()->all(),
            'objectives_updated'        => $afterObj->keys()->intersect($beforeObj->keys())
                ->filter(fn ($k) => $beforeObj->get($k) != $afterObj->get($k))
                ->values()
                ->all(),
        ];
    }

    /**
     * Resolve effective opportunity detector configuration for a client,
     * merging customer-specific overrides over global defaults.
     */
    public function getEffectiveOpportunityConfiguration(Client $client): array
    {
        $defaults = config('intelligence.opportunity_defaults', []);
        $activeConfig = \App\Models\ClientFindingConfiguration::forClient($client->id)->active()->first();

        if (! $activeConfig || empty($activeConfig->configuration_json['opportunity_detectors'])) {
            return $defaults;
        }

        $clientDetectors = $activeConfig->configuration_json['opportunity_detectors'];
        $effective = $defaults;

        foreach ($clientDetectors as $detector) {
            $key = $detector['key'] ?? null;
            if (! $key) {
                continue;
            }

            if (isset($effective[$key])) {
                $effective[$key] = array_replace_recursive($effective[$key], $detector);
            } else {
                $effective[$key] = $detector;
            }
        }

        return $effective;
    }

    /**
     * Safely upgrade an existing v1 ClientFindingConfiguration to v2.
     */
    public function upgradeToV2(\App\Models\ClientFindingConfiguration $config, ?int $userId = null): \App\Models\ClientFindingConfiguration
    {
        $data = $config->configuration_json;
        $data['schema_version'] = self::SCHEMA_VERSION_V2;
        if (empty($data['opportunity_detectors'])) {
            $defaults = config('intelligence.opportunity_defaults', []);
            $data['opportunity_detectors'] = array_values($defaults);
        }

        $newConfig = new \App\Models\ClientFindingConfiguration([
            'client_id'          => $config->client_id,
            'version'            => \App\Models\ClientFindingConfiguration::nextVersionForClient($config->client_id),
            'configuration_json' => $data,
            'schema_version'     => self::SCHEMA_VERSION_V2,
            'rules_count'        => count($data['rules'] ?? []),
            'status'             => 'active',
            'created_by'         => $userId ?? $config->created_by,
        ]);

        $newConfig->activate();

        return $newConfig;
    }

    /**
     * Generate the strict JSON Schema for client-specific findings configuration.
     */
    public function generateJsonSchema(Client $client): array
    {
        $availableMetrics = FindingMetricRegistry::getAvailableMetricsForClient($client);
        $metricKeys = array_column($availableMetrics, 'key');

        return [
            '$schema'     => 'https://json-schema.org/draft/2020-12/schema',
            'title'       => "FindingRulesConfiguration_{$client->id}",
            'description' => "Schema for {$client->name} findings rules configuration.",
            'type'        => 'object',
            'required'    => ['schema_version', 'client', 'rules'],
            'properties'  => [
                '$schema'            => ['type' => 'string'],
                'schema_version'     => [
                    'type' => 'string',
                    'enum' => self::SUPPORTED_SCHEMA_VERSIONS,
                ],
                'client'             => [
                    'type'       => 'object',
                    'required'   => ['id', 'name'],
                    'properties' => [
                        'id'   => ['type' => 'integer', 'const' => $client->id],
                        'name' => ['type' => 'string'],
                    ],
                ],
                'available_metrics'  => ['type' => 'array'],
                'allowed_operators'  => ['type' => 'array'],
                'allowed_severities' => ['type' => 'array'],
                'allowed_periods'    => ['type' => 'array'],
                '_instructions'      => ['type' => 'string'],
                'rules'              => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'required'   => ['key', 'name', 'enabled', 'metric_a', 'operator', 'threshold', 'period_days', 'severity'],
                        'properties' => [
                            'key'           => [
                                'type'    => 'string',
                                'pattern' => '^[a-z0-9_.-]+$',
                            ],
                            'name'          => ['type' => 'string', 'minLength' => 3, 'maxLength' => 120],
                            'enabled'       => ['type' => 'boolean'],
                            'metric_a'      => [
                                'type' => 'string',
                                'enum' => ! empty($metricKeys) ? $metricKeys : ['none'],
                            ],
                            'metric_b'      => [
                                'type' => 'string',
                                'enum' => ! empty($metricKeys) ? $metricKeys : ['none'],
                            ],
                            'operator'      => [
                                'type' => 'string',
                                'enum' => self::ALLOWED_OPERATORS,
                            ],
                            'threshold'     => ['type' => 'number'],
                            'period_days'   => [
                                'type' => 'integer',
                                'enum' => self::ALLOWED_PERIODS,
                            ],
                            'severity'      => [
                                'type' => 'string',
                                'enum' => self::ALLOWED_SEVERITIES,
                            ],
                            'quality_gates' => [
                                'type'       => 'object',
                                'properties' => [
                                    'minimum_revenue'  => ['type' => 'number', 'minimum' => 0],
                                    'minimum_sessions' => ['type' => 'integer', 'minimum' => 0],
                                    'minimum_orders'   => ['type' => 'integer', 'minimum' => 0],
                                ],
                                'additionalProperties' => false,
                            ],
                        ],
                        'allOf'      => [
                            [
                                'if'   => [
                                    'properties' => ['operator' => ['const' => 'percentage_difference']],
                                ],
                                'then' => [
                                    'required' => ['metric_b'],
                                ],
                            ],
                        ],
                        'additionalProperties' => false,
                    ],
                ],
                'opportunity_detectors' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'required'   => ['key', 'name', 'enabled'],
                        'properties' => [
                            'key'                  => ['type' => 'string'],
                            'name'                 => ['type' => 'string'],
                            'enabled'              => ['type' => 'boolean'],
                            'evaluation_frequency' => ['type' => 'string'],
                            'min_order_count'      => ['type' => 'integer'],
                            'thresholds'           => ['type' => 'object'],
                            'business_objectives'  => ['type' => 'object'],
                            'default_owner_role'   => ['type' => 'string'],
                        ],
                    ],
                ],
                'order_settings' => [
                    'type' => 'object',
                ],
                'disable_builtin_detectors' => [
                    'type' => 'boolean',
                ],
                'performance_objectives' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'required'   => ['key', 'name', 'enabled', 'objective_type', 'origin', 'alignment', 'measurement_period', 'baseline'],
                        'properties' => [
                            'key'            => ['type' => 'string', 'pattern' => '^[a-z0-9_-]+$'],
                            'name'           => ['type' => 'string', 'minLength' => 3, 'maxLength' => 160],
                            'enabled'        => ['type' => 'boolean'],
                            'objective_type' => ['type' => 'string', 'enum' => self::OBJECTIVE_TYPES],
                            'origin'         => [
                                'type'       => 'object',
                                'required'   => ['type', 'verification_status'],
                                'properties' => [
                                    'type'                => ['type' => 'string', 'enum' => self::ORIGIN_TYPES],
                                    'verification_status' => ['type' => 'string', 'enum' => self::VERIFICATION_STATUSES],
                                    'service_package'     => ['type' => ['string', 'null']],
                                    'agreement_reference' => ['type' => ['string', 'null']],
                                    'commencement_date'   => ['type' => ['string', 'null']],
                                ],
                            ],
                            'alignment'      => ['type' => 'object'],
                            'metric'         => ['type' => 'object'],
                            'measurement_period' => [
                                'type'       => 'object',
                                'required'   => ['type'],
                                'properties' => [
                                    'type'                    => ['type' => 'string', 'enum' => self::MEASUREMENT_PERIOD_TYPES],
                                    'rolling_days'            => ['type' => 'integer', 'minimum' => 7],
                                    'closed_periods_only'     => ['type' => 'boolean'],
                                    'evaluation_frequency'    => ['type' => 'string', 'enum' => ['daily', 'weekly', 'monthly']],
                                    'commencement_date'       => ['type' => ['string', 'null']],
                                    'engagement_months'       => ['type' => 'integer', 'minimum' => 1],
                                    'measurement_start_month' => ['type' => 'integer', 'minimum' => 1],
                                    'measurement_end_month'   => ['type' => 'integer', 'minimum' => 1],
                                    'annualization'           => ['type' => 'object'],
                                ],
                            ],
                            'baseline' => [
                                'type'       => 'object',
                                'required'   => ['mode'],
                                'properties' => [
                                    'mode'                  => ['type' => 'string', 'enum' => self::BASELINE_MODES],
                                    'months_count'          => ['type' => 'integer', 'minimum' => 1],
                                    'amount'                => ['type' => 'number', 'minimum' => 0],
                                    'annual_baseline_basis' => ['type' => 'string', 'enum' => ['full_prior_year', 'fixed_amount']],
                                ],
                            ],
                            'baseline_sufficiency'    => ['type' => 'object'],
                            'materiality_gates'       => ['type' => 'object'],
                            'satisfaction_mode'       => ['type' => 'string', 'enum' => ['single', 'any_of', 'all_of']],
                            'target'                  => ['type' => 'object'],
                            'commitment_alternatives' => ['type' => 'array'],
                            'finding_emission'        => ['type' => 'object'],
                        ],
                    ],
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    /**
     * Create a zip file containing finding-rules.json and finding-rules.schema.json.
     * Returns the temporary zip file path.
     */
    public function generateDownloadZip(Client $client): string
    {
        $template = $this->generateTemplate($client);
        $schema   = $this->generateJsonSchema($client);

        $tempDir = storage_path('app/temp');
        if (! is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }

        $zipPath = $tempDir . "/finding-rules-client-{$client->id}-" . time() . '.zip';

        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
            $zip->addFromString('finding-rules.json', json_encode($template, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $zip->addFromString('finding-rules.schema.json', json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $zip->close();
        }

        return $zipPath;
    }
}
