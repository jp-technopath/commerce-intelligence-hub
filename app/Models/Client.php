<?php

namespace App\Models;

use App\Enums\ClientStatus;
use App\Services\PM\IdentityResolverService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class Client extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'slug',
        'industry',
        'platform_type',
        'jira_project_key',
        'timezone',
        'currency',
        'monthly_allocated_hours',
        'status',
        'mcp_enabled',
        'mcp_pilot_approved',
        'mcp_proposals_enabled',
        'mcp_proposals_disabled_at',
        'mcp_proposals_disabled_reason',
        'mcp_writes_enabled',
        'mcp_writes_disabled_at',
        'mcp_writes_disabled_reason',
        'mcp_disabled_at',
        'mcp_disabled_reason',
        'project_lead_id',
        'notes',
        'business_context',
        'monitoring_config',
        'findings_comparison_period',
        'is_internal',
        'business_profile_json',
    ];

    protected $casts = [
        'status' => ClientStatus::class,
        'monthly_allocated_hours' => 'integer',
        'mcp_enabled' => 'boolean',
        'mcp_pilot_approved' => 'boolean',
        'mcp_proposals_enabled' => 'boolean',
        'mcp_proposals_disabled_at' => 'datetime',
        'mcp_writes_enabled' => 'boolean',
        'mcp_writes_disabled_at' => 'datetime',
        'mcp_disabled_at' => 'datetime',
        'monitoring_config' => 'array',
        'business_profile_json' => 'array',
        'is_internal' => 'boolean',
    ];

    public static function generateUniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::limit(Str::slug($name) ?: 'client', 88, '');
        $candidate = $base;
        $counter = 2;

        if (! Schema::hasTable('clients') || ! Schema::hasColumn('clients', 'slug')) {
            return $candidate;
        }

        while (static::query()
            ->where('slug', $candidate)
            ->when($ignoreId !== null, fn (Builder $q) => $q->where('id', '!=', $ignoreId))
            ->exists()
        ) {
            $candidate = "{$base}-{$counter}";
            $counter++;
        }

        return $candidate;
    }

    /**
     * Explicit fail-closed operational control check for MCP access.
     */
    public function isApprovedMcpPilot(): bool
    {
        if ((bool) ($this->mcp_pilot_approved ?? false)) {
            return true;
        }

        if (! is_string($this->slug) || $this->slug === '') {
            return false;
        }

        $approved = array_values(array_filter(array_map(
            static fn ($v): string => trim((string) $v),
            (array) config('mcp.approved_pilot_client_slugs', []),
        ), static fn (string $v): bool => $v !== ''));

        return in_array($this->slug, $approved, true);
    }

    public function isMcpEnabled(): bool
    {
        if (! (bool) config('mcp.enabled', true)) {
            return false;
        }

        if (! (bool) $this->mcp_enabled) {
            return false;
        }

        $statusValue = $this->status instanceof ClientStatus
            ? $this->status->value
            : (string) $this->status;

        if ($statusValue !== ClientStatus::Active->value) {
            return false;
        }

        if (! (bool) config('mcp.allow_external_customers', false) && ! $this->isApprovedMcpPilot()) {
            if (! $this->isInternal() || $this->integrations()->exists()) {
                return false;
            }
        }

        return true;
    }

    public function isMcpProposalsEnabled(): bool
    {
        if (! $this->isMcpEnabled()) {
            return false;
        }

        if ((bool) config('mcp.proposals_enabled', true) && (bool) ($this->mcp_proposals_enabled ?? false)) {
            return true;
        }

        return $this->isMcpWritesEnabled();
    }

    public function isMcpWritesEnabled(): bool
    {
        if (! $this->isMcpEnabled()) {
            return false;
        }

        if (! app(\App\Services\Mcp\McpAuthorizationService::class)->isGlobalWritesEnabled($this)) {
            return false;
        }

        return (bool) ($this->mcp_writes_enabled ?? false);
    }

    public function mcpContentProposals(): HasMany
    {
        return $this->hasMany(McpContentProposal::class);
    }

    public function mcpAuditLogs(): HasMany
    {
        return $this->hasMany(McpAuditLog::class);
    }

    public function mcpUsageDailyRollups(): HasMany
    {
        return $this->hasMany(McpUsageDailyRollup::class);
    }

    public function mcpConfigurations(): HasMany
    {
        return $this->hasMany(ClientMcpConfiguration::class);
    }

    public function activeMcpConfiguration(): HasOne
    {
        return $this->hasOne(ClientMcpConfiguration::class)
            ->where('status', ClientMcpConfiguration::STATUS_ACTIVE)
            ->latestOfMany('version');
    }

    // ── Monitoring config helpers ────────────────────────────────────────

    /**
     * Get all monitored metrics for a given type by aggregating across active integrations.
     * Each integration only contributes metrics for its applicable categories.
     */
    public function getMonitoredMetricsForType(string $type): array
    {
        $metrics = $this->integrations()
            ->where('status', 'active')
            ->get()
            ->flatMap(fn (Integration $integration) => $integration->getMonitoredMetrics($type))
            ->unique()
            ->values()
            ->toArray();

        // Fall back to all metrics if no integrations are configured
        if (empty($metrics)) {
            return Integration::getAllMetricsForCategory($type);
        }

        return $metrics;
    }

    /**
     * Get comparison period for the findings engine.
     * Uses the client-level setting, falls back to 7 days.
     */
    public function getComparisonPeriodForType(string $type): int
    {
        return $this->findings_comparison_period ?? 7;
    }

    /**
     * Get threshold for a metric key (e.g. 'revenue_decrease').
     * Checks client overrides first, falls back to global config.
     */
    public function getThreshold(string $key): float
    {
        $thresholds = $this->monitoring_config['thresholds'] ?? [];

        // Thresholds stored as array of objects: [{metric, value, severity}]
        foreach ($thresholds as $row) {
            if (($row['metric'] ?? null) === $key) {
                return (float) ($row['value'] ?? 0);
            }
        }

        // Fall back to global config
        return (float) config("intelligence.thresholds.{$key}", 0.10);
    }

    /**
     * Get forced severity for a metric, or null to use calculated severity.
     */
    public function getSeverityOverride(string $metricKey): ?string
    {
        $thresholds = $this->monitoring_config['thresholds'] ?? [];

        foreach ($thresholds as $row) {
            if (($row['metric'] ?? null) === $metricKey && ! empty($row['severity'])) {
                return $row['severity'];
            }
        }

        return null;
    }

    /**
     * Check whether built-in anomaly detectors (commerce, behavioral, funnels) are enabled.
     * When false, only custom client finding rules evaluate.
     */
    public function builtinDetectorsEnabled(): bool
    {
        return ! ($this->monitoring_config['disable_builtin_detectors'] ?? false);
    }

    /**
     * Whether this client has an authoritative ERP attribution integration and agreed
     * ScaleSmart/Internet-derived attribution methodology configured.
     */
    public function hasVerifiedErpAttributionIntegration(): bool
    {
        $activeTypes = array_map('strtolower', $this->getActiveIntegrationTypes());
        if (in_array('erp_attribution', $activeTypes, true)) {
            return true;
        }

        return ! empty($this->monitoring_config['erp_attribution']['verified'])
            && ! empty($this->monitoring_config['erp_attribution']['methodology_agreed']);
    }

    /**
     * Get the integration types this client actually has connected.
     * Returns array like ['ga4', 'adobe_commerce', 'clarity'].
     */
    public function getActiveIntegrationTypes(): array
    {
        return $this->integrations()
            ->where('status', 'active')
            ->pluck('integration_type')
            ->map(fn ($t) => is_object($t) ? $t->value : $t)
            ->unique()
            ->values()
            ->toArray();
    }

    // ── Relationships ────────────────────────────────────────────────────

    public function integrations(): HasMany
    {
        return $this->hasMany(Integration::class);
    }

    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    public function commerceMetrics(): HasMany
    {
        return $this->hasMany(CommerceMetric::class);
    }

    public function behavioralMetrics(): HasMany
    {
        return $this->hasMany(BehavioralMetric::class);
    }

    public function findings(): HasMany
    {
        return $this->hasMany(Finding::class);
    }

    public function customerVisibleFindings(): HasMany
    {
        return $this->hasMany(Finding::class)->customerVisible();
    }

    public function internalFindings(): HasMany
    {
        return $this->hasMany(Finding::class)->internal();
    }

    public function deployments(): HasMany
    {
        return $this->hasMany(Deployment::class);
    }

    public function healthScores(): HasMany
    {
        return $this->hasMany(ClientHealthScore::class);
    }

    public function latestHealthScore(): HasOne
    {
        return $this->hasOne(ClientHealthScore::class)->latestOfMany('date');
    }

    public function openFindings(): HasMany
    {
        return $this->hasMany(Finding::class)->whereIn('status', ['new', 'investigating', 'accepted']);
    }

    public function performanceMetrics(): HasMany
    {
        return $this->hasMany(PerformanceMetric::class);
    }

    public function inventoryMetrics(): HasMany
    {
        return $this->hasMany(InventoryMetric::class);
    }

    public function emailMarketingMetrics(): HasMany
    {
        return $this->hasMany(EmailMarketingMetric::class);
    }

    public function clientMeetings(): HasMany
    {
        return $this->hasMany(ClientMeeting::class);
    }

    public function findingConfigurations(): HasMany
    {
        return $this->hasMany(ClientFindingConfiguration::class);
    }

    public function activeFindingConfiguration(): HasOne
    {
        return $this->hasOne(ClientFindingConfiguration::class)->where('status', ClientFindingConfiguration::STATUS_ACTIVE);
    }

    public function projectLead(): BelongsTo
    {
        return $this->belongsTo(User::class, 'project_lead_id');
    }

    protected static function booted(): void
    {
        static::saving(function (Client $client) {
            if (Schema::hasColumn('clients', 'slug')) {
                if (blank($client->slug) && filled($client->name)) {
                    $client->slug = static::generateUniqueSlug($client->name, $client->id);
                } elseif (filled($client->slug)) {
                    $client->slug = Str::slug((string) $client->slug) ?: static::generateUniqueSlug((string) $client->name, $client->id);
                }
            }

            if (Schema::hasColumn('clients', 'mcp_enabled') && $client->isDirty('mcp_enabled')) {
                if ((bool) $client->mcp_enabled) {
                    $client->mcp_disabled_at = null;
                    $client->mcp_disabled_reason = null;
                } else {
                    $client->mcp_disabled_at ??= now();
                }
            }

            if ($client->exists && $client->isDirty('monitoring_config')) {
                $original = $client->getOriginal('monitoring_config');
                if (is_string($original)) {
                    $original = json_decode($original, true) ?: [];
                }
                if (is_array($original) && ! empty($original)) {
                    $incoming = is_array($client->monitoring_config) ? $client->monitoring_config : [];
                    $manager = new \App\Services\Configuration\ClientConfigurationManager();
                    $client->monitoring_config = $manager->validateConfig(
                        $manager->mergePreservingProtectedKeys(
                            $original,
                            $incoming,
                            \App\Services\Configuration\ClientConfigurationManager::PROTECTED_CLIENT_KEYS
                        )
                    );
                }
            }
        });

        static::saved(function (Client $client) {
            if ($client->project_lead_id) {
                $client->reattributeMeetingsToLead();
            }

            if ($client->wasChanged('mcp_enabled') || $client->wasChanged('mcp_pilot_approved') || $client->wasChanged('mcp_proposals_enabled') || $client->wasChanged('mcp_writes_enabled') || $client->wasChanged('mcp_disabled_reason')) {
                app(\App\Services\Mcp\McpScopeRegistrar::class)->sync();

                if (Schema::hasTable('client_configuration_audits')) {
                    app(\App\Services\Configuration\ClientConfigurationManager::class)->recordAudit(
                        clientId: (int) $client->id,
                        integrationId: null,
                        actorUserId: auth()->id(),
                        configScope: 'client.mcp_access',
                        version: 1,
                        changedKeys: array_values(array_intersect(array_keys($client->getChanges()), ['mcp_enabled', 'mcp_pilot_approved', 'mcp_proposals_enabled', 'mcp_proposals_disabled_at', 'mcp_proposals_disabled_reason', 'mcp_writes_enabled', 'mcp_writes_disabled_at', 'mcp_writes_disabled_reason', 'mcp_disabled_at', 'mcp_disabled_reason'])),
                        before: [
                            'mcp_enabled' => (bool) $client->getOriginal('mcp_enabled'),
                            'mcp_pilot_approved' => (bool) $client->getOriginal('mcp_pilot_approved'),
                            'mcp_proposals_enabled' => (bool) $client->getOriginal('mcp_proposals_enabled'),
                            'mcp_writes_enabled' => (bool) $client->getOriginal('mcp_writes_enabled'),
                            'mcp_disabled_reason' => $client->getOriginal('mcp_disabled_reason'),
                        ],
                        after: [
                            'mcp_enabled' => (bool) $client->mcp_enabled,
                            'mcp_pilot_approved' => (bool) $client->mcp_pilot_approved,
                            'mcp_proposals_enabled' => (bool) $client->mcp_proposals_enabled,
                            'mcp_writes_enabled' => (bool) $client->mcp_writes_enabled,
                            'mcp_disabled_reason' => $client->mcp_disabled_reason,
                        ],
                        source: app()->runningInConsole() ? 'cli_or_test' : 'filament_or_web',
                        ipAddress: request()?->ip(),
                    );
                }
            }
        });
    }

    /**
     * Re-attribute any meetings for this client that belong to the project lead.
     */
    public function reattributeMeetingsToLead(): int
    {
        if (! $this->project_lead_id) {
            return 0;
        }

        $lead = User::find($this->project_lead_id);
        if (! $lead) {
            return 0;
        }

        $leadEmails = IdentityResolverService::getUserEmails($lead);

        $count = 0;
        $meetings = $this->clientMeetings()->get();
        foreach ($meetings as $meeting) {
            if ($this->shouldAttributeMeetingToLead($meeting, $lead, $leadEmails)) {
                if ($meeting->internal_owner_id !== $this->project_lead_id) {
                    $meeting->update(['internal_owner_id' => $this->project_lead_id]);
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Determine if a meeting for this client should be attributed to the project lead.
     */
    public function shouldAttributeMeetingToLead(ClientMeeting $meeting, User $lead, array $leadEmails = []): bool
    {
        // 1. External client organized meeting -> always attribute to Project Lead
        if ($meeting->isOrganizedByExternalParty()) {
            return true;
        }

        $meta = $meeting->metadata ?? [];
        $organizerEmail = strtolower(trim($meta['organizer_email'] ?? ''));
        $creatorEmail = strtolower(trim($meta['creator_email'] ?? ''));

        // 2. Group/resource calendar meeting -> always attribute to Project Lead
        if (str_ends_with($organizerEmail, '@group.calendar.google.com') || str_ends_with($organizerEmail, '@resource.calendar.google.com')) {
            return true;
        }

        $leadEmails = ! empty($leadEmails) ? $leadEmails : IdentityResolverService::getUserEmails($lead);

        // 3. Meeting created or organized by the Project Lead
        if ((! empty($creatorEmail) && in_array($creatorEmail, $leadEmails, true)) ||
            (! empty($organizerEmail) && in_array($organizerEmail, $leadEmails, true))) {
            return true;
        }

        // 4. Meeting with external client attendees -> always attribute to Project Lead
        if (! empty($meeting->external_attendees)) {
            return true;
        }

        // 5. Meeting without metadata or creator/organizer
        if (empty($organizerEmail) && empty($creatorEmail)) {
            return true;
        }

        // 6. Current owner is NOT the genuine creator or organizer of the meeting
        $currentOwner = $meeting->internalOwner;
        if ($currentOwner) {
            $ownerEmails = IdentityResolverService::getUserEmails($currentOwner);

            $isOwnerGenuine = (! empty($creatorEmail) && in_array($creatorEmail, $ownerEmails, true))
                || (! empty($organizerEmail) && in_array($organizerEmail, $ownerEmails, true));

            if (! $isOwnerGenuine) {
                return true;
            }
        }

        return false;
    }

    /**
     * Backward-compatible alias for reattributeMeetingsToLead.
     */
    public function reattributeExternalMeetingsToLead(): int
    {
        return $this->reattributeMeetingsToLead();
    }

    /**
     * Scope query to only clients that have an assigned Jira project code.
     */
    public function scopeWithJiraProjectKey(Builder $query): Builder
    {
        return $query->whereNotNull('jira_project_key')->where('jira_project_key', '!=', '');
    }

    /**
     * Check if this client has a valid Jira project code.
     */
    public function hasJiraProjectKey(): bool
    {
        return ! empty($this->jira_project_key);
    }

    /**
     * Get normalized Jira project keys associated with this client.
     * Supports comma-separated keys (e.g. 'GKSSC, GSM').
     *
     * @return array<string>
     */
    public function getNormalizedJiraProjectKeysAttribute(): array
    {
        $raw = $this->jira_project_key;
        if (empty($raw)) {
            return [];
        }

        $keys = array_map(
            fn ($k) => strtoupper(trim($k)),
            explode(',', $raw)
        );

        return array_values(array_unique(array_filter($keys, fn ($k) => $k !== '')));
    }

    /**
     * Check if this client represents an internal agency workspace, test fixture, or tracking project.
     */
    public function isInternal(): bool
    {
        $config = is_array($this->monitoring_config)
            ? $this->monitoring_config
            : (json_decode((string) $this->monitoring_config, true) ?: []);

        if (! empty($config['is_synthetic_fixture'])) {
            return true;
        }

        if (isset($this->attributes['is_internal']) && (bool) $this->attributes['is_internal']) {
            return true;
        }

        if (isset($this->attributes['is_internal']) && ! (bool) $this->attributes['is_internal']) {
            return false;
        }

        return str_contains(strtolower($this->name ?? ''), 'technopath internal')
            || in_array($this->jira_project_key, ['TEC', 'AGENCY'], true);
    }

    /**
     * Scope query to only real external clients (excluding internal agency entities).
     */
    public function scopeExternal(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->where('is_internal', false)
              ->orWhereNull('is_internal');
        })
        ->where(function ($q) {
            $q->whereNull('name')
              ->orWhere('name', 'NOT LIKE', '%Technopath Internal%');
        })
        ->where(function ($q) {
            $q->whereNull('jira_project_key')
              ->orWhereNotIn('jira_project_key', ['TEC', 'AGENCY']);
        });
    }

    /**
     * Scope query to internal agency entities only.
     */
    public function scopeInternal(Builder $query): Builder
    {
        return $query->where(function ($q) {
            $q->where('is_internal', true)
              ->orWhere('name', 'LIKE', '%Technopath Internal%')
              ->orWhereIn('jira_project_key', ['TEC', 'AGENCY']);
        });
    }
}

