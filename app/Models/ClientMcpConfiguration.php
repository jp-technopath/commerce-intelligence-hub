<?php

namespace App\Models;

use App\Services\Configuration\ClientConfigurationManager;
use App\Services\Mcp\McpAuthorizationService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ClientMcpConfiguration extends Model
{
    use HasFactory;

    public const STATUS_DRAFT = 'draft';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_ARCHIVED = 'archived';

    protected $fillable = [
        'client_id',
        'version',
        'schema_version',
        'status',
        'knowledge_json',
        'rules_json',
        'policy_json',
        'config_hash',
        'change_summary',
        'previous_active_version',
        'created_by',
        'activated_by',
        'activated_at',
    ];

    protected $casts = [
        'version' => 'integer',
        'previous_active_version' => 'integer',
        'knowledge_json' => 'array',
        'rules_json' => 'array',
        'policy_json' => 'array',
        'activated_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $model): void {
            $model->schema_version = $model->schema_version ?: '1.0';
            $model->config_hash = self::computeHash(
                is_array($model->knowledge_json) ? $model->knowledge_json : [],
                is_array($model->rules_json) ? $model->rules_json : [],
                is_array($model->policy_json) ? $model->policy_json : [],
                (string) $model->schema_version,
            );
        });
    }

    public static function computeHash(
        array $knowledge,
        array $rules,
        array $policy,
        string $schemaVersion = '1.0',
    ): string {
        return hash('sha256', json_encode([
            'schema_version' => $schemaVersion,
            'knowledge' => $knowledge,
            'rules' => $rules,
            'policy' => $policy,
        ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '{}');
    }

    public static function nextVersionForClient(int $clientId): int
    {
        $max = static::query()->where('client_id', $clientId)->max('version');

        return ((int) $max) + 1;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function activator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'activated_by');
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
     * Activate this version atomically with explicit mcp.config_publish check & audit trail.
     *
     * @throws AuthorizationException
     */
    public function activate(User $actor): bool
    {
        $client = $this->client ?? Client::query()->findOrFail($this->client_id);

        if (! app(McpAuthorizationService::class)->userHasMcpPermission($actor, $client, 'mcp.config_publish')) {
            throw new AuthorizationException('User is not authorized to publish MCP configurations (mcp.config_publish required).');
        }

        return DB::transaction(function () use ($client, $actor): bool {
            $prevActive = static::query()
                ->where('client_id', $client->id)
                ->where('id', '!=', $this->id)
                ->where('status', self::STATUS_ACTIVE)
                ->orderByDesc('version')
                ->first();

            if ($this->previous_active_version === null) {
                $this->previous_active_version = $prevActive?->version;
            }

            static::query()
                ->where('client_id', $client->id)
                ->where('id', '!=', $this->id)
                ->where('status', self::STATUS_ACTIVE)
                ->update(['status' => self::STATUS_ARCHIVED]);

            $this->status = self::STATUS_ACTIVE;
            $this->activated_by = $actor->id;
            $this->activated_at = now();

            $saved = $this->save();

            if (Schema::hasTable('client_configuration_audits')) {
                app(ClientConfigurationManager::class)->recordAudit(
                    clientId: (int) $client->id,
                    integrationId: null,
                    actorUserId: (int) $actor->id,
                    configScope: 'client.mcp_configuration',
                    version: (int) $this->version,
                    changedKeys: ['status', 'knowledge_json', 'rules_json', 'policy_json'],
                    before: $prevActive ? [
                        'version' => $prevActive->version,
                        'config_hash' => $prevActive->config_hash,
                    ] : [],
                    after: [
                        'version' => $this->version,
                        'config_hash' => $this->config_hash,
                        'change_summary' => $this->change_summary,
                    ],
                    source: app()->runningInConsole() ? 'cli_or_test' : 'filament_or_web',
                    ipAddress: request()?->ip(),
                );
            }

            Cache::forget("mcp_ctx:v1:c{$client->id}");

            return $saved;
        });
    }

    /**
     * Roll back the currently active MCP configuration to its immediate predecessor.
     *
     * @throws AuthorizationException
     */
    public function rollbackToPrevious(User $actor): ?self
    {
        $client = $this->client ?? Client::query()->findOrFail($this->client_id);

        if (! app(McpAuthorizationService::class)->userHasMcpPermission($actor, $client, 'mcp.config_publish')) {
            throw new AuthorizationException('User is not authorized to roll back MCP configurations (mcp.config_publish required).');
        }

        return DB::transaction(function () use ($client, $actor): ?self {
            $previousVersionNumber = $this->previous_active_version;

            static::query()
                ->where('client_id', $client->id)
                ->where('status', self::STATUS_ACTIVE)
                ->update(['status' => self::STATUS_ARCHIVED]);

            if ($previousVersionNumber === null) {
                if (Schema::hasTable('client_configuration_audits')) {
                    app(ClientConfigurationManager::class)->recordAudit(
                        clientId: (int) $client->id,
                        integrationId: null,
                        actorUserId: (int) $actor->id,
                        configScope: 'client.mcp_configuration_rollback',
                        version: (int) $this->version,
                        changedKeys: ['status'],
                        before: ['version' => $this->version, 'status' => self::STATUS_ACTIVE],
                        after: ['version' => null, 'status' => 'none_active'],
                        source: app()->runningInConsole() ? 'cli_or_test' : 'filament_or_web',
                        ipAddress: request()?->ip(),
                    );
                }

                Cache::forget("mcp_ctx:v1:c{$client->id}");

                return null;
            }

            $target = static::query()
                ->where('client_id', $client->id)
                ->where('version', $previousVersionNumber)
                ->first();

            if (! $target) {
                Cache::forget("mcp_ctx:v1:c{$client->id}");

                return null;
            }

            $rolledBack = static::create([
                'client_id' => $client->id,
                'version' => static::nextVersionForClient((int) $client->id),
                'schema_version' => $target->schema_version,
                'status' => self::STATUS_ACTIVE,
                'knowledge_json' => $target->knowledge_json,
                'rules_json' => $target->rules_json,
                'policy_json' => $target->policy_json,
                'change_summary' => "Rollback to v{$target->version}",
                'previous_active_version' => $this->version,
                'created_by' => $actor->id,
                'activated_by' => $actor->id,
                'activated_at' => now(),
            ]);

            if (Schema::hasTable('client_configuration_audits')) {
                app(ClientConfigurationManager::class)->recordAudit(
                    clientId: (int) $client->id,
                    integrationId: null,
                    actorUserId: (int) $actor->id,
                    configScope: 'client.mcp_configuration_rollback',
                    version: (int) $rolledBack->version,
                    changedKeys: ['status', 'knowledge_json', 'rules_json', 'policy_json'],
                    before: ['version' => $this->version, 'config_hash' => $this->config_hash],
                    after: ['version' => $rolledBack->version, 'restored_from_version' => $target->version, 'config_hash' => $rolledBack->config_hash],
                    source: app()->runningInConsole() ? 'cli_or_test' : 'filament_or_web',
                    ipAddress: request()?->ip(),
                );
            }

            Cache::forget("mcp_ctx:v1:c{$client->id}");

            return $rolledBack;
        });
    }
}
