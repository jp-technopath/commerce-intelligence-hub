<?php

namespace App\Services\Mcp;

use App\Enums\ClientStatus;
use App\Models\Client;
use App\Models\McpAuditLog;
use App\Models\McpContentProposal;
use App\Models\Project;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use League\OAuth2\Server\Entities\ScopeEntityInterface;

class McpAuthorizationService
{
    public const SCOPE_USE = 'mcp:use';

    public const CLIENT_SCOPE_PREFIX = 'mcp:client:';

    public static function clientScope(Client|string $client): string
    {
        $slug = $client instanceof Client ? (string) $client->slug : $client;

        return self::CLIENT_SCOPE_PREFIX . $slug;
    }

    /**
     * @param  iterable<int, ScopeEntityInterface|string>  $scopes
     * @return list<string>
     */
    public static function extractClientSlugsFromScopes(iterable $scopes): array
    {
        $slugs = [];

        foreach ($scopes as $scope) {
            $id = $scope instanceof ScopeEntityInterface ? $scope->getIdentifier() : (string) $scope;
            if (str_starts_with($id, self::CLIENT_SCOPE_PREFIX)) {
                $slug = substr($id, strlen(self::CLIENT_SCOPE_PREFIX));
                if ($slug !== '') {
                    $slugs[] = $slug;
                }
            }
        }

        return array_values(array_unique($slugs));
    }

    /**
     * Fail-closed tenant authorization for MCP.
     *
     * Intentionally bypasses legacy fallbacks in User::isSuperAdmin() (domain
     * email wildcarding, empty-assignment bootstrap fallback, and global is_admin
     * without an explicit active UserRoleAssignment row).
     */
    public function isUserAuthorizedForClient(User $user, Client $client): bool
    {
        if (! $this->passesCustomerAccessPolicy($user, $client)) {
            return false;
        }

        $assignments = UserRoleAssignment::query()
            ->where('user_id', $user->id)
            ->currentlyActive()
            ->with('role')
            ->get();

        if ($assignments->isEmpty()) {
            return false;
        }

        $clientProjectIds = null;

        foreach ($assignments as $assignment) {
            $roleName = $assignment->role?->name;
            if ($roleName === null) {
                continue;
            }

            // Global or client-specific super_admin assignment must still be an active row.
            if (in_array($roleName, [Role::ROLE_SUPER_ADMIN, 'Super Admin'], true)) {
                if ($assignment->client_id === null || (int) $assignment->client_id === (int) $client->id) {
                    return true;
                }
            }

            if ($assignment->client_id !== null && (int) $assignment->client_id === (int) $client->id) {
                return true;
            }

            if ($assignment->project_id !== null) {
                $clientProjectIds ??= Project::query()
                    ->where('client_id', $client->id)
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                if (in_array((int) $assignment->project_id, $clientProjectIds, true)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Enforce optional per-customer MCP user restrictions (internal_staff_only, allowed_user_ids)
     * before granting OAuth consent, token issuance/refresh, or tool calls.
     */
    protected function passesCustomerAccessPolicy(User $user, Client $client): bool
    {
        if (! Schema::hasTable('client_mcp_configurations')) {
            return true;
        }

        $activeConfig = app(McpCustomerContextService::class)->getActiveConfiguration($client);
        $policy = is_array($activeConfig?->policy_json) ? $activeConfig->policy_json : [];

        if (! empty($policy['internal_staff_only'])) {
            $email = strtolower(trim((string) ($user->email ?? '')));
            $atPos = strrpos($email, '@');
            $domain = $atPos !== false ? substr($email, $atPos + 1) : '';
            $allowedDomains = array_map(
                static fn ($d): string => strtolower(trim((string) $d)),
                (array) config('mcp.internal_staff_domains', ['technopath.co']),
            );

            if ($domain === '' || ! in_array($domain, $allowedDomains, true)) {
                return false;
            }
        }

        if (! empty($policy['allowed_user_ids']) && is_array($policy['allowed_user_ids'])) {
            $allowedIds = array_map('intval', $policy['allowed_user_ids']);
            if (! in_array((int) $user->id, $allowedIds, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Explicit opt-in permissions that MUST NOT be auto-granted via Super Admin wildcard.
     *
     * @var list<string>
     */
    public const WRITE_GOVERNANCE_PERMISSIONS = [
        'mcp.content_propose',
        'mcp.content_approve',
        'mcp.content_publish',
    ];

    /**
     * Fail-closed customer-scoped permission check for MCP tools and governance.
     */
    public function userHasMcpPermission(User $user, Client $client, string $permission): bool
    {
        if (! $this->isUserAuthorizedForClient($user, $client)) {
            return false;
        }

        $assignments = UserRoleAssignment::query()
            ->where('user_id', $user->id)
            ->currentlyActive()
            ->with('role.permissions')
            ->get();

        if ($assignments->isEmpty()) {
            return false;
        }

        $clientProjectIds = null;
        $requiresExplicitGrant = in_array($permission, self::WRITE_GOVERNANCE_PERMISSIONS, true);

        foreach ($assignments as $assignment) {
            $role = $assignment->role;
            if (! $role) {
                continue;
            }

            $roleName = (string) $role->name;
            $isSuperAdmin = in_array($roleName, [Role::ROLE_SUPER_ADMIN, 'Super Admin'], true);

            if (! $requiresExplicitGrant && $isSuperAdmin && ($assignment->client_id === null || (int) $assignment->client_id === (int) $client->id)) {
                return true;
            }

            $appliesToClient = $assignment->client_id !== null && (int) $assignment->client_id === (int) $client->id;
            if (! $appliesToClient && $assignment->project_id !== null) {
                $clientProjectIds ??= Project::query()
                    ->where('client_id', $client->id)
                    ->pluck('id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all();

                $appliesToClient = in_array((int) $assignment->project_id, $clientProjectIds, true);
            }

            if ($appliesToClient && $role->permissions->contains('name', $permission)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Collection<int, Client>
     */
    public function getAuthorizedMcpClientsForUser(User $user): Collection
    {
        if (! (bool) config('mcp.enabled', true)) {
            return collect();
        }

        return Client::query()
            ->where('mcp_enabled', true)
            ->where('status', ClientStatus::Active->value)
            ->orderBy('name')
            ->get()
            ->filter(fn (Client $client): bool => $this->isUserAuthorizedForClient($user, $client))
            ->values();
    }

    /**
     * @return list<string>
     */
    public function activeRoleNamesForClient(User $user, Client $client): array
    {
        $clientProjectIds = Project::query()
            ->where('client_id', $client->id)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        return UserRoleAssignment::query()
            ->where('user_id', $user->id)
            ->currentlyActive()
            ->with('role')
            ->get()
            ->filter(function (UserRoleAssignment $assignment) use ($client, $clientProjectIds): bool {
                $roleName = $assignment->role?->name;
                if ($roleName === null) {
                    return false;
                }

                if (in_array($roleName, [Role::ROLE_SUPER_ADMIN, 'Super Admin'], true)) {
                    return $assignment->client_id === null || (int) $assignment->client_id === (int) $client->id;
                }

                if ($assignment->client_id !== null && (int) $assignment->client_id === (int) $client->id) {
                    return true;
                }

                return $assignment->project_id !== null
                    && in_array((int) $assignment->project_id, $clientProjectIds, true);
            })
            ->map(static fn (UserRoleAssignment $assignment): string => (string) $assignment->role->name)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Toggle client MCP operational control immediately, syncing Passport scopes
     * and optionally revoking all active tokens bound to this customer.
     */
    public function setClientMcpAccess(
        Client $client,
        bool $enabled,
        ?User $actor = null,
        ?string $reason = null,
        bool $revokeTokens = false,
        ?bool $pilotApproved = null,
    ): int {
        $revokedCount = 0;

        DB::transaction(function () use ($client, $enabled, $reason, $revokeTokens, $pilotApproved, &$revokedCount): void {
            $client->mcp_enabled = $enabled;
            if ($pilotApproved !== null && Schema::hasColumn('clients', 'mcp_pilot_approved')) {
                $client->mcp_pilot_approved = $pilotApproved;
            }
            $client->mcp_disabled_reason = $enabled ? null : ($reason ?: 'Disabled by operator');
            $client->mcp_disabled_at = $enabled ? null : now();
            $client->save();

            if (! $enabled && $revokeTokens) {
                $revokedCount = $this->revokeTokensForClient($client);
            }
        });

        app(McpScopeRegistrar::class)->sync();

        if (Schema::hasTable('mcp_audit_logs')) {
            McpAuditLog::create([
                'correlation_id' => (string) Str::uuid(),
                'client_id' => $client->id,
                'user_id' => $actor?->id,
                'event_type' => $enabled ? 'mcp_client_enabled' : 'mcp_client_disabled',
                'status' => 'success',
                'http_status' => 200,
                'redacted_params_json' => [
                    'mcp_enabled' => $enabled,
                    'mcp_pilot_approved' => $pilotApproved ?? (bool) ($client->mcp_pilot_approved ?? false),
                    'reason' => $reason,
                    'tokens_revoked' => $revokedCount,
                ],
                'ip_address' => request()?->ip(),
            ]);
        }

        return $revokedCount;
    }

    /**
     * Customer-level Phase 3 proposal control (allows creating, reviewing, and approving proposals while writes stay disabled).
     */
    public function setClientMcpProposalAccess(
        Client $client,
        bool $enabled,
        ?User $actor = null,
        ?string $reason = null,
    ): void {
        DB::transaction(function () use ($client, $enabled, $reason): void {
            if (Schema::hasColumn('clients', 'mcp_proposals_enabled')) {
                $client->mcp_proposals_enabled = $enabled;
                $client->mcp_proposals_disabled_reason = $enabled ? null : ($reason ?: 'Proposals disabled by operator');
                $client->mcp_proposals_disabled_at = $enabled ? null : now();
                $client->save();
            }
        });

        if (Schema::hasTable('mcp_audit_logs')) {
            McpAuditLog::create([
                'correlation_id' => (string) Str::uuid(),
                'client_id' => $client->id,
                'user_id' => $actor?->id,
                'event_type' => $enabled ? 'mcp_client_proposals_enabled' : 'mcp_client_proposals_disabled',
                'status' => 'success',
                'http_status' => 200,
                'redacted_params_json' => [
                    'mcp_proposals_enabled' => $enabled,
                    'reason' => $reason,
                ],
                'ip_address' => request()?->ip(),
            ]);
        }
    }

    public function isGlobalWritesEnabled(?Client $client = null): bool
    {
        if (! (bool) config('mcp.enabled', true) || (bool) env('MCP_WRITES_KILL_SWITCH', false)) {
            return false;
        }

        if ((bool) config('mcp.writes_enabled', false)) {
            return true;
        }

        if (! Schema::hasTable('mcp_operational_controls')) {
            return false;
        }

        $row = DB::table('mcp_operational_controls')
            ->where('control_key', 'global_writes')
            ->first();

        if (! $row || ! (bool) $row->is_enabled) {
            return false;
        }

        if ($row->expires_at !== null && Carbon::parse($row->expires_at)->isPast()) {
            return false;
        }

        if ($client !== null && $row->allowed_client_id !== null && (int) $row->allowed_client_id !== (int) $client->id) {
            return false;
        }

        return true;
    }

    /**
     * Enforce any proposal-specific operational lease when config('mcp.writes_enabled') is false.
     *
     * @throws AuthorizationException
     */
    public function assertGlobalWritePermittedForProposal(McpContentProposal $proposal): void
    {
        $client = $proposal->client ?? Client::query()->find($proposal->client_id);
        if (! $this->isGlobalWritesEnabled($client)) {
            throw new AuthorizationException('MCP write execution is currently disabled.');
        }

        if ((bool) config('mcp.writes_enabled', false) || ! Schema::hasTable('mcp_operational_controls')) {
            return;
        }

        $row = DB::table('mcp_operational_controls')
            ->where('control_key', 'global_writes')
            ->first();

        if (! $row || ! (bool) $row->is_enabled) {
            throw new AuthorizationException('MCP write execution is currently disabled.');
        }

        if ($row->allowed_client_id !== null && (int) $row->allowed_client_id !== (int) $proposal->client_id) {
            throw new AuthorizationException('Active operational write window is restricted to a different customer.');
        }

        $pinnedUuid = is_string($row->allowed_proposal_uuid) ? trim($row->allowed_proposal_uuid) : '';
        if ($pinnedUuid !== '' && ! hash_equals($pinnedUuid, (string) $proposal->uuid)) {
            throw new AuthorizationException("Active operational write window permits only proposal [{$pinnedUuid}].");
        }
    }

    public function setGlobalMcpWriteWindow(
        bool $enabled,
        ?Client $allowedClient = null,
        ?string $allowedProposalUuid = null,
        int $ttlMinutes = 10,
        ?User $actor = null,
        ?string $reason = null,
    ): void {
        if (Schema::hasTable('mcp_operational_controls')) {
            $now = now();
            DB::table('mcp_operational_controls')->updateOrInsert(
                ['control_key' => 'global_writes'],
                [
                    'is_enabled' => $enabled,
                    'allowed_client_id' => $enabled ? $allowedClient?->id : null,
                    'allowed_proposal_uuid' => $enabled && $allowedProposalUuid ? trim($allowedProposalUuid) : null,
                    'expires_at' => $enabled ? $now->copy()->addMinutes(max(1, min($ttlMinutes, 60))) : null,
                    'updated_by_user_id' => $actor?->id,
                    'reason' => $reason ? mb_substr($reason, 0, 255) : null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ],
            );
        }

        if (Schema::hasTable('mcp_audit_logs')) {
            McpAuditLog::create([
                'correlation_id' => (string) Str::uuid(),
                'client_id' => $allowedClient?->id,
                'user_id' => $actor?->id,
                'event_type' => $enabled ? 'mcp_global_writes_enabled' : 'mcp_global_writes_disabled',
                'status' => 'success',
                'http_status' => 200,
                'redacted_params_json' => [
                    'is_enabled' => $enabled,
                    'allowed_client_id' => $enabled ? $allowedClient?->id : null,
                    'allowed_proposal_uuid' => $enabled ? $allowedProposalUuid : null,
                    'ttl_minutes' => $enabled ? max(1, min($ttlMinutes, 60)) : null,
                    'reason' => $reason,
                ],
                'ip_address' => request()?->ip(),
            ]);
        }
    }

    /**
     * Customer-level Phase 3 write kill switch (independent of read-only MCP access).
     */
    public function setClientMcpWriteAccess(
        Client $client,
        bool $enabled,
        ?User $actor = null,
        ?string $reason = null,
    ): void {
        DB::transaction(function () use ($client, $enabled, $reason): void {
            if (Schema::hasColumn('clients', 'mcp_writes_enabled')) {
                $client->mcp_writes_enabled = $enabled;
                $client->mcp_writes_disabled_reason = $enabled ? null : ($reason ?: 'Writes disabled by operator');
                $client->mcp_writes_disabled_at = $enabled ? null : now();
                $client->save();
            }
        });

        if (Schema::hasTable('mcp_audit_logs')) {
            McpAuditLog::create([
                'correlation_id' => (string) Str::uuid(),
                'client_id' => $client->id,
                'user_id' => $actor?->id,
                'event_type' => $enabled ? 'mcp_client_writes_enabled' : 'mcp_client_writes_disabled',
                'status' => 'success',
                'http_status' => 200,
                'redacted_params_json' => [
                    'mcp_writes_enabled' => $enabled,
                    'reason' => $reason,
                ],
                'ip_address' => request()?->ip(),
            ]);
        }
    }

    /**
     * Revoke all active access & refresh tokens scoped to the given customer.
     */
    public function revokeTokensForClient(Client $client, ?User $user = null): int
    {
        if (! Schema::hasTable('oauth_access_tokens')) {
            return 0;
        }

        $targetScope = self::clientScope($client);

        $matchingTokenIds = Token::query()
            ->where('revoked', false)
            ->when($user !== null, fn ($q) => $q->where('user_id', $user->id))
            ->get()
            ->filter(function (Token $token) use ($targetScope): bool {
                $scopes = is_array($token->scopes) ? $token->scopes : [];

                return in_array($targetScope, $scopes, true);
            })
            ->pluck('id')
            ->values()
            ->all();

        if ($matchingTokenIds === []) {
            return 0;
        }

        Token::query()->whereIn('id', $matchingTokenIds)->update(['revoked' => true]);

        if (Schema::hasTable('oauth_refresh_tokens')) {
            RefreshToken::query()
                ->whereIn('access_token_id', $matchingTokenIds)
                ->update(['revoked' => true]);
        }

        if (Schema::hasTable('mcp_audit_logs')) {
            McpAuditLog::create([
                'correlation_id' => (string) Str::uuid(),
                'client_id' => $client->id,
                'user_id' => $user?->id ?? auth()->id(),
                'event_type' => 'oauth_tokens_revoked_for_client',
                'status' => 'revoked',
                'http_status' => 200,
                'redacted_params_json' => [
                    'scope' => $targetScope,
                    'revoked_token_count' => count($matchingTokenIds),
                ],
                'ip_address' => request()?->ip(),
            ]);
        }

        return count($matchingTokenIds);
    }
}
