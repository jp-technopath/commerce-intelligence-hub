<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class McpContentProposal extends Model
{
    use HasFactory;

    public const TYPE_CONTENT_UPDATE = 'content_update';

    public const TYPE_ROLLBACK = 'rollback';

    public const STATUS_PENDING_APPROVAL = 'pending_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_STALE_BLOCKED = 'stale_blocked';

    public const STATUS_EXECUTING = 'executing';

    public const STATUS_PUBLISHED = 'published';

    public const STATUS_UNCERTAIN_RECONCILIATION = 'uncertain_reconciliation_required';

    public const STATUS_FAILED = 'failed';

    public const STATUS_ROLLED_BACK = 'rolled_back';

    protected $fillable = [
        'uuid',
        'client_id',
        'integration_id',
        'proposal_type',
        'rollback_of_proposal_id',
        'platform',
        'sku',
        'magento_product_id',
        'store_code',
        'configuration_version',
        'config_hash',
        'customer_intelligence_fingerprint',
        'status',
        'changed_fields_json',
        'before_values_json',
        'proposed_values_json',
        'after_values_json',
        'baseline_fingerprint',
        'approved_baseline_fingerprint',
        'approved_config_hash',
        'validation_result_json',
        'attribute_scope_snapshot_json',
        'verification_result_json',
        'rationale',
        'idempotency_key',
        'execution_lock_token',
        'proposed_by_user_id',
        'proposed_oauth_client_id',
        'reviewed_by_user_id',
        'reviewed_at',
        'review_notes',
        'approved_by_user_id',
        'approved_at',
        'executed_by_user_id',
        'executed_at',
        'verified_at',
        'expires_at',
        'failure_reason',
        'history_events_json',
    ];

    protected $casts = [
        'magento_product_id' => 'integer',
        'configuration_version' => 'integer',
        'changed_fields_json' => 'array',
        'before_values_json' => 'array',
        'proposed_values_json' => 'array',
        'after_values_json' => 'array',
        'validation_result_json' => 'array',
        'attribute_scope_snapshot_json' => 'array',
        'verification_result_json' => 'array',
        'history_events_json' => 'array',
        'reviewed_at' => 'datetime',
        'approved_at' => 'datetime',
        'executed_at' => 'datetime',
        'verified_at' => 'datetime',
        'expires_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $proposal): void {
            if (empty($proposal->uuid)) {
                $proposal->uuid = (string) Str::uuid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(Integration::class);
    }

    public function proposer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'proposed_by_user_id');
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function executor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'executed_by_user_id');
    }

    public function rollbackSource(): BelongsTo
    {
        return $this->belongsTo(self::class, 'rollback_of_proposal_id');
    }

    public function rollbacks(): HasMany
    {
        return $this->hasMany(self::class, 'rollback_of_proposal_id');
    }

    public function scopeForClient(Builder $query, int|Client $client): Builder
    {
        $clientId = $client instanceof Client ? $client->id : $client;

        return $query->where('client_id', $clientId);
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function appendHistoryEvent(string $event, ?User $actor, string $summary, array $meta = []): void
    {
        $events = is_array($this->history_events_json) ? $this->history_events_json : [];
        $events[] = array_filter([
            'at' => now()->toIso8601String(),
            'event' => $event,
            'actor_user_id' => $actor?->id,
            'actor_name' => $actor?->name,
            'summary' => $summary,
            'meta' => $meta !== [] ? $meta : null,
        ], static fn ($v): bool => $v !== null);

        $this->history_events_json = $events;
    }
}
