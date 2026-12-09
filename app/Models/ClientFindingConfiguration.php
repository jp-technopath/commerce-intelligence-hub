<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

class ClientFindingConfiguration extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            if (empty($model->schema_version) && is_array($model->configuration_json)) {
                $model->schema_version = (string) ($model->configuration_json['schema_version'] ?? '1.0');
            }
        });
    }

    public const STATUS_DRAFT    = 'draft';
    public const STATUS_ACTIVE   = 'active';
    public const STATUS_ARCHIVED = 'archived';

    protected $fillable = [
        'client_id',
        'version',
        'configuration_json',
        'schema_version',
        'rules_count',
        'status',
        'created_by',
        'activated_at',
    ];

    protected $casts = [
        'configuration_json' => 'array',
        'version'            => 'integer',
        'rules_count'        => 'integer',
        'activated_at'       => 'datetime',
    ];

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ACTIVE);
    }

    public function scopeDraft(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_DRAFT);
    }

    public function scopeArchived(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_ARCHIVED);
    }

    public function scopeForClient(Builder $query, int|Client $client): Builder
    {
        $clientId = $client instanceof Client ? $client->id : $client;
        return $query->where('client_id', $clientId);
    }

    /**
     * Activate this configuration version, archiving any previously active version.
     */
    public function activate(?User $actor = null): bool
    {
        $clientId = (int) $this->client_id;

        return DB::transaction(function () use ($clientId, $actor) {
            // Capture the previously active version (or null for a client's initial activation)
            // so rollback restores exact pre-deployment state even if an old archived version existed.
            $prevActive = static::where('client_id', $this->client_id)
                ->where('id', '!=', $this->id)
                ->where('status', self::STATUS_ACTIVE)
                ->orderByDesc('version')
                ->first(['id', 'version']);

            $configJson = is_array($this->configuration_json) ? $this->configuration_json : [];
            $meta = is_array($configJson['_meta'] ?? null) ? $configJson['_meta'] : [];
            if (! array_key_exists('previous_active_version', $meta)) {
                $meta['previous_active_version'] = $prevActive ? (int) $prevActive->version : null;
                $configJson['_meta'] = $meta;
                $this->configuration_json = $configJson;
            }

            // Archive any currently active configurations for this client
            static::where('client_id', $this->client_id)
                ->where('id', '!=', $this->id)
                ->where('status', self::STATUS_ACTIVE)
                ->update(['status' => self::STATUS_ARCHIVED]);

            $this->status       = self::STATUS_ACTIVE;
            $this->activated_at = now();

            $saved = $this->save();
            $this->syncActiveScorecards($actor);

            DB::afterCommit(function () use ($clientId): void {
                app(\App\Services\Intelligence\FindingDashboardCacheService::class)
                    ->invalidateForClient($clientId);
            });

            return $saved;
        });
    }

    /**
     * Customer-scoped rollback to the exact pre-activation configuration (or pre-configuration empty state).
     * Never modifies other customers and always preserves historical snapshots and findings.
     */
    public function rollback(?User $actor = null): ?self
    {
        $clientId = (int) $this->client_id;

        return DB::transaction(function () use ($clientId, $actor) {
            $meta = is_array($this->configuration_json['_meta'] ?? null) ? $this->configuration_json['_meta'] : [];

            $previous = null;
            if (array_key_exists('previous_active_version', $meta)) {
                if ($meta['previous_active_version'] !== null) {
                    $previous = static::where('client_id', $this->client_id)
                        ->where('version', (int) $meta['previous_active_version'])
                        ->first();
                }
            } else {
                $previous = static::where('client_id', $this->client_id)
                    ->where('version', '<', $this->version)
                    ->orderBy('version', 'desc')
                    ->first();
            }

            // Always archive this configuration even when rolling back a customer's first config
            $this->status = self::STATUS_ARCHIVED;
            $this->save();

            if ($previous) {
                $previous->status       = self::STATUS_ACTIVE;
                $previous->activated_at = now();
                $previous->save();
                $previous->syncActiveScorecards($actor);
            } else {
                static::deactivateAllClientObjectivesAndFindings(
                    $clientId,
                    $actor,
                    "Rolled back configuration v{$this->version} to pre-configuration state (historical records preserved)."
                );
            }

            DB::afterCommit(function () use ($clientId): void {
                app(\App\Services\Intelligence\FindingDashboardCacheService::class)
                    ->invalidateForClient($clientId);
            });

            return $previous;
        });
    }

    /**
     * Deactivate all live scorecards and close open Business Performance findings for a single client
     * while preserving all historical snapshot rows and finding audit records.
     */
    public static function deactivateAllClientObjectivesAndFindings(
        int $clientId,
        ?User $actor = null,
        string $reason = 'Deactivated via configuration rollback (historical records preserved).'
    ): void {
        if (\Illuminate\Support\Facades\Schema::hasTable('client_business_objective_snapshots')) {
            ClientBusinessObjectiveSnapshot::where('client_id', $clientId)
                ->where('evaluation_mode', \App\Services\Intelligence\BusinessObjectiveEvaluator::MODE_LIVE)
                ->where('is_active_scorecard', true)
                ->update(['is_active_scorecard' => false]);
        }

        if (\Illuminate\Support\Facades\Schema::hasTable('findings')) {
            $openPerfFindings = Finding::where('client_id', $clientId)
                ->where('finding_pillar', \App\Enums\FindingPillar::BusinessPerformance->value)
                ->openForDeduplication()
                ->get();

            foreach ($openPerfFindings as $finding) {
                $meta = is_array($finding->metadata_json) ? $finding->metadata_json : [];
                $meta['deactivated_by_config_rollback'] = true;
                $meta['deactivated_at'] = now()->toIso8601String();
                $finding->update(['metadata_json' => $meta]);
                $finding->transitionTo(\App\Enums\FindingStatus::Dismissed, $actor, $reason);
            }
        }
    }

    /**
     * Synchronize live active scorecard flags and open objective findings to strictly reflect
     * this active config version & enabled non-draft objectives for this client only.
     */
    public function syncActiveScorecards(?User $actor = null): void
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('client_business_objective_snapshots')) {
            return;
        }

        $client = $this->relationLoaded('client') ? $this->client : Client::find($this->client_id);
        if (! $client) {
            return;
        }

        $objectives = is_array($this->configuration_json['performance_objectives'] ?? null)
            ? $this->configuration_json['performance_objectives']
            : [];

        $evaluator = app(\App\Services\Intelligence\BusinessObjectiveEvaluator::class);
        $enabledHashes = [];

        foreach ($objectives as $obj) {
            if (! is_array($obj) || empty($obj['key']) || empty($obj['enabled'])) {
                continue;
            }
            $isDraft = ($obj['origin']['type'] ?? '') === 'discussion_draft'
                || ($obj['origin']['verification_status'] ?? '') === 'discussion_draft_unconfirmed';
            if ($isDraft) {
                continue;
            }
            $enabledHashes[(string) $obj['key']] = $evaluator->computeObjectiveConfigHash($client, $obj);
        }

        // Deactivate any previously active scorecard not belonging to this active version/hash
        ClientBusinessObjectiveSnapshot::where('client_id', $this->client_id)
            ->where('evaluation_mode', \App\Services\Intelligence\BusinessObjectiveEvaluator::MODE_LIVE)
            ->where('is_active_scorecard', true)
            ->update(['is_active_scorecard' => false]);

        foreach ($enabledHashes as $objKey => $cfgHash) {
            $latestForVer = ClientBusinessObjectiveSnapshot::where('client_id', $this->client_id)
                ->where('objective_key', $objKey)
                ->where('evaluation_mode', \App\Services\Intelligence\BusinessObjectiveEvaluator::MODE_LIVE)
                ->where('config_version', (int) $this->version)
                ->where('config_hash', $cfgHash)
                ->orderByDesc('window_end')
                ->orderByDesc('revision_number')
                ->orderByDesc('id')
                ->first();

            if ($latestForVer) {
                $latestForVer->update(['is_active_scorecard' => true]);
            }
        }

        // Also dismiss open Business Performance findings whose objective_key is no longer enabled
        if (\Illuminate\Support\Facades\Schema::hasTable('findings')) {
            $activeKeys = array_keys($enabledHashes);
            $openPerfFindings = Finding::where('client_id', $this->client_id)
                ->where('finding_pillar', \App\Enums\FindingPillar::BusinessPerformance->value)
                ->openForDeduplication()
                ->get();

            foreach ($openPerfFindings as $finding) {
                if (! in_array((string) $finding->objective_key, $activeKeys, true)) {
                    $meta = is_array($finding->metadata_json) ? $finding->metadata_json : [];
                    $meta['deactivated_by_config_rollback'] = true;
                    $meta['deactivated_at'] = now()->toIso8601String();
                    $finding->update(['metadata_json' => $meta]);
                    $finding->transitionTo(
                        \App\Enums\FindingStatus::Dismissed,
                        $actor,
                        "Objective '{$finding->objective_key}' deactivated after configuration v{$this->version} transition."
                    );
                }
            }
        }
    }

    /**
     * Get the next version number for a client.
     */
    public static function nextVersionForClient(int $clientId): int
    {
        $max = static::where('client_id', $clientId)->max('version');
        return ($max ?? 0) + 1;
    }
}
