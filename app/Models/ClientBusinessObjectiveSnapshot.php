<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\FindingValence;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ClientBusinessObjectiveSnapshot extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (empty($model->evidence_hash)) {
                $model->evidence_hash = hash('sha256', json_encode([
                    'objective_key'  => $model->objective_key,
                    'period_key'     => $model->period_key,
                    'actual_value'   => $model->actual_value,
                    'baseline_value' => $model->baseline_value,
                    'target_value'   => $model->target_value,
                    'state'          => $model->evaluation_state,
                ], JSON_THROW_ON_ERROR));
            }
            if (empty($model->revision_number)) {
                $model->revision_number = 1;
            }
            if (empty($model->last_verified_at)) {
                $model->last_verified_at = $model->evaluated_at ?? now();
            }
        });
    }

    protected $fillable = [
        'client_id',
        'configuration_id',
        'config_version',
        'config_hash',
        'evidence_hash',
        'objective_uid',
        'objective_key',
        'name',
        'objective_type',
        'origin_type',
        'verification_status',
        'satisfaction_mode',
        'strategic_goal',
        'project_id',
        'default_pm_project_key',
        'responsible_role',
        'responsible_user_id',
        'metric_key',
        'metric_unit',
        'currency_code',
        'timezone',
        'evaluation_mode',
        'revision_number',
        'period_key',
        'is_period_closed',
        'is_active_scorecard',
        'window_start',
        'window_end',
        'baseline_start',
        'baseline_end',
        'actual_value',
        'annualized_actual_value',
        'baseline_value',
        'annualized_baseline_value',
        'comparable_ytd_baseline_value',
        'target_value',
        'expected_paced_value',
        'delta_amount',
        'delta_pct',
        'comparable_ytd_delta_pct',
        'target_achievement_pct',
        'paced_variance_pct',
        'consecutive_qualifying_periods',
        'evaluation_state',
        'valence',
        'confidence_score',
        'freshness_state',
        'latest_source_sync_at',
        'latest_source_data_date',
        'linked_finding_id',
        'supersedes_snapshot_id',
        'revision_reason',
        'overlap_group_key',
        'objective_definition_json',
        'alternatives_json',
        'evidence_summary_json',
        'as_of_at',
        'evaluated_at',
        'last_verified_at',
    ];

    protected $casts = [
        'config_version'                 => 'integer',
        'revision_number'                => 'integer',
        'is_period_closed'               => 'boolean',
        'is_active_scorecard'            => 'boolean',
        'window_start'                   => 'date',
        'window_end'                     => 'date',
        'baseline_start'                 => 'date',
        'baseline_end'                   => 'date',
        'actual_value'                   => 'decimal:2',
        'annualized_actual_value'        => 'decimal:2',
        'baseline_value'                 => 'decimal:2',
        'annualized_baseline_value'      => 'decimal:2',
        'comparable_ytd_baseline_value'  => 'decimal:2',
        'target_value'                   => 'decimal:2',
        'expected_paced_value'           => 'decimal:2',
        'delta_amount'                   => 'decimal:2',
        'delta_pct'                      => 'decimal:2',
        'comparable_ytd_delta_pct'       => 'decimal:2',
        'target_achievement_pct'         => 'decimal:2',
        'paced_variance_pct'             => 'decimal:2',
        'consecutive_qualifying_periods' => 'integer',
        'valence'                        => FindingValence::class,
        'confidence_score'               => 'decimal:2',
        'latest_source_sync_at'          => 'datetime',
        'latest_source_data_date'        => 'date',
        'objective_definition_json'      => 'array',
        'alternatives_json'              => 'array',
        'evidence_summary_json'          => 'array',
        'as_of_at'                       => 'datetime',
        'evaluated_at'                   => 'datetime',
        'last_verified_at'               => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function configuration(): BelongsTo
    {
        return $this->belongsTo(ClientFindingConfiguration::class, 'configuration_id');
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function responsibleUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_user_id');
    }

    public function linkedFinding(): BelongsTo
    {
        return $this->belongsTo(Finding::class, 'linked_finding_id');
    }

    public function scopeActiveScorecards(Builder $query): Builder
    {
        return $query->where('evaluation_mode', 'live')
            ->where('is_active_scorecard', true);
    }
}
