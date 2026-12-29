<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

class User extends Authenticatable implements FilamentUser, OAuthenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'google_id',
        'avatar_url',
        'is_admin',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'is_admin'          => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::updating(function (self $user): void {
            if ($user->isDirty('is_admin') && $user->getOriginal('is_admin') && ! $user->is_admin) {
                $stillHasGlobalSuperAdminRow = $user->activeRoleAssignments()
                    ->whereNull('client_id')
                    ->whereHas('role', fn ($q) => $q->whereIn('name', [Role::ROLE_SUPER_ADMIN, 'Super Admin']))
                    ->exists();

                if (! $stillHasGlobalSuperAdminRow) {
                    static::assertRemainsAtLeastOneSuperAdmin(excludingUserId: (int) $user->id);
                }
            }
        });
    }

    /**
     * Deployment & administration lockout prevention guard: ensures at least one
     * explicit active Super Admin remains before removing admin privileges.
     *
     * @throws \DomainException
     */
    public static function assertRemainsAtLeastOneSuperAdmin(?int $excludingUserId = null, ?int $excludingAssignmentId = null): void
    {
        $hasOtherIsAdmin = static::query()
            ->where('is_admin', true)
            ->when($excludingUserId !== null, fn ($q) => $q->where('id', '!=', $excludingUserId))
            ->exists();

        if ($hasOtherIsAdmin) {
            return;
        }

        $hasOtherSuperAdminRow = UserRoleAssignment::query()
            ->currentlyActive()
            ->whereNull('client_id')
            ->when($excludingUserId !== null, fn ($q) => $q->where('user_id', '!=', $excludingUserId))
            ->when($excludingAssignmentId !== null, fn ($q) => $q->where('id', '!=', $excludingAssignmentId))
            ->whereHas('role', fn ($q) => $q->whereIn('name', [Role::ROLE_SUPER_ADMIN, 'Super Admin']))
            ->exists();

        if (! $hasOtherSuperAdminRow) {
            throw new \DomainException('Cannot remove or deactivate the last active Super Admin account in Forge.');
        }
    }

    /**
     * Restrict Filament admin panel access to explicit internal staff or customer portal
     * users holding at least one active, non-expired panel-capable role assignment.
     */
    public function canAccessPanel(Panel $panel): bool
    {
        if ($this->isInternalStaff()) {
            return true;
        }

        $panelPermissions = [
            'dashboard.view',
            'mcp.content_review',
            'mcp.content_approve',
            'mcp.content_publish',
        ];

        $assignments = $this->activeRoleAssignments()->with('role.permissions')->get();
        foreach ($assignments as $assignment) {
            if ($assignment->role && $assignment->role->permissions->whereIn('name', $panelPermissions)->isNotEmpty()) {
                return true;
            }
        }

        return $this->roles()
            ->whereHas('permissions', fn ($q) => $q->whereIn('name', $panelPermissions))
            ->exists();
    }

    // ── Meeting Agent Relationships ──────────────────────────────────────

    public function ownedMeetings(): HasMany
    {
        return $this->hasMany(ClientMeeting::class, 'internal_owner_id');
    }

    public function connectedAccounts(): HasMany
    {
        return $this->hasMany(ConnectedAccount::class);
    }

    // ── Google Workspace Helpers ─────────────────────────────────────────

    public function googleWorkspaceAccount(): ?ConnectedAccount
    {
        return $this->connectedAccounts()
            ->active()
            ->provider('google_workspace')
            ->first();
    }

    public function hasGoogleWorkspace(): bool
    {
        return $this->googleWorkspaceAccount() !== null;
    }

    public function hasMeetingAgentScope(string $scope): bool
    {
        return $this->googleWorkspaceAccount()?->hasScope($scope) ?? false;
    }

    // ── Jira Integration Helpers ─────────────────────────────────────────

    public function jiraAccount(): ?ConnectedAccount
    {
        $account = $this->connectedAccounts()
            ->active()
            ->provider('jira')
            ->first();

        if ($account) {
            return $account;
        }

        $effective = \App\Services\PM\IdentityResolverService::resolveEffectiveUser($this);
        if ($effective->id !== $this->id) {
            return $effective->jiraAccount();
        }

        return null;
    }

    public function hasJira(): bool
    {
        return $this->jiraAccount() !== null;
    }

    // ── Roles and Permissions Helpers ─────────────────────────────────────

    /**
     * All role assignments (active and inactive for audit trail).
     */
    public function roleAssignments(): HasMany
    {
        return $this->hasMany(UserRoleAssignment::class);
    }

    /**
     * Currently active and non-expired role assignments.
     */
    public function activeRoleAssignments(): HasMany
    {
        return $this->hasMany(UserRoleAssignment::class)->currentlyActive();
    }

    /**
     * The roles that belong to the user (legacy table).
     * @deprecated Use roleAssignments / activeRoleAssignments instead.
     */
    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class);
    }

    /**
     * Check direct super-admin privileges (explicit `is_admin` flag or active `super_admin` assignment).
     * Never grants implicit super-admin privileges by email domain or empty-table fallback.
     */
    private function hasDirectSuperAdminPrivilege(): bool
    {
        if ($this->is_admin) {
            return true;
        }

        return $this->activeRoleAssignments()
            ->whereNull('client_id')
            ->whereHas('role', function ($q) {
                $q->where('name', Role::ROLE_SUPER_ADMIN)
                    ->orWhere('name', 'Super Admin');
            })
            ->exists();
    }

    /**
     * Check explicit internal Technopath staff role assignments.
     * Never infers internal staff from email domain alone or customer/MCP roles.
     */
    private function hasDirectInternalStaffPrivilege(): bool
    {
        if ($this->hasDirectSuperAdminPrivilege()) {
            return true;
        }

        return $this->activeRoleAssignments()
            ->whereHas('role', fn ($q) => $q->whereIn('name', Role::INTERNAL_STAFF_ROLES))
            ->exists()
            || $this->roles()->whereIn('name', Role::INTERNAL_STAFF_ROLES)->exists();
    }

    /**
     * Check if user is an explicit Super Admin (via is_admin flag or active super_admin assignment).
     */
    public function isSuperAdmin(): bool
    {
        return $this->hasDirectSuperAdminPrivilege();
    }

    /**
     * Check if the user's email belongs to an internal Technopath domain.
     */
    public function hasInternalEmailDomain(): bool
    {
        $email = strtolower(trim((string) ($this->email ?? '')));
        $atPos = strrpos($email, '@');
        if ($atPos === false) {
            return false;
        }

        $domain = substr($email, $atPos + 1);
        if ($domain === '') {
            return false;
        }

        $allowedDomains = array_map(
            static fn ($d): string => strtolower(trim((string) $d)),
            (array) config('mcp.internal_staff_domains', ['technopath.co']),
        );

        return in_array($domain, $allowedDomains, true);
    }

    /**
     * Explicit check for internal Technopath staff.
     *
     * Intentionally never treats product_owner, customer_admin, client_user, or
     * additive mcp_* roles as implicit internal staff for external users.
     */
    public function isInternalStaff(): bool
    {
        return $this->isSuperAdmin() || $this->hasDirectInternalStaffPrivilege();
    }

    /**
     * Check if the user is strictly scoped as a Customer/Client portal user (never internal staff).
     */
    public function isClientOnly(): bool
    {
        if ($this->hasDirectInternalStaffPrivilege()) {
            return false;
        }

        $clientFacingRoles = array_merge(
            [Role::ROLE_CLIENT_USER, 'Client', Role::ROLE_CUSTOMER_ADMIN, Role::ROLE_PRODUCT_OWNER],
            Role::MCP_ADDITIVE_ROLES,
        );

        $hasCustomerScopedRole = $this->activeRoleAssignments()
            ->whereHas('role', fn ($q) => $q->whereIn('name', $clientFacingRoles))
            ->exists()
            || $this->roles()->whereIn('name', $clientFacingRoles)->exists();

        if (! $hasCustomerScopedRole) {
            return false;
        }

        $hasUnlistedNonInternalRole = $this->activeRoleAssignments()
            ->whereHas('role', fn ($q) => $q->whereNotIn('name', $clientFacingRoles))
            ->exists();

        return ! $hasUnlistedNonInternalRole;
    }

    /**
     * Check if the user has a specific role, optionally scoped by client or project.
     */
    public function hasRole(string|array $role, ?int $clientId = null, ?int $projectId = null): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $roleNames = is_array($role) ? $role : [$role];

        // Check active scoped role assignments
        $query = $this->activeRoleAssignments()
            ->whereHas('role', function ($q) use ($roleNames) {
                $q->whereIn('name', $roleNames);
            });

        if ($clientId !== null) {
            $query->where(function ($q) use ($clientId) {
                $q->whereNull('client_id')->orWhere('client_id', $clientId);
            });
        }

        if ($projectId !== null) {
            $query->where(function ($q) use ($projectId) {
                $q->whereNull('project_id')->orWhere('project_id', $projectId);
            });
        }

        if ($query->exists()) {
            return true;
        }

        // Backward compatibility fallback to legacy role_user pivot
        return $this->roles()->whereIn('name', $roleNames)->exists();
    }

    /**
     * Check if the user has a specific permission (via scoped roles or legacy roles).
     *
     * Global Super Admin never overrides MCP customer isolation, approval separation,
     * or opt-in MCP write-governance permissions.
     */
    public function hasPermission(string $permission, ?int $clientId = null, ?int $projectId = null): bool
    {
        $isMcpPermission = str_starts_with($permission, 'mcp.');

        if ($isMcpPermission) {
            if ($clientId === null) {
                return false;
            }

            $client = Client::query()->find($clientId);
            if (! $client instanceof Client) {
                return false;
            }

            return app(\App\Services\Mcp\McpAuthorizationService::class)->userHasMcpPermission($this, $client, $permission);
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        // Search active role assignments matching scope
        $assignments = $this->activeRoleAssignments()
            ->with(['role.permissions'])
            ->get();

        foreach ($assignments as $assignment) {
            // Check scope match
            if ($clientId !== null && $assignment->client_id !== null && (int) $assignment->client_id !== (int) $clientId) {
                continue;
            }

            if ($projectId !== null && $assignment->project_id !== null && (int) $assignment->project_id !== (int) $projectId) {
                continue;
            }

            if ($assignment->role && $assignment->role->permissions->contains('name', $permission)) {
                return true;
            }
        }

        // Backward compatibility fallback to legacy role_user pivot
        return $this->roles()
            ->whereHas('permissions', function ($query) use ($permission) {
                $query->where('name', $permission);
            })
            ->exists();
    }

    /**
     * Get list of client IDs assigned to this user (or ['*'] if Super Admin).
     * @return array<int|string>
     */
    public function getAssignedClientIds(?string $roleName = null): array
    {
        if ($this->isSuperAdmin()) {
            return ['*'];
        }

        if ($roleName === null) {
            $hasGlobalClientPortfolioRead = $this->activeRoleAssignments()
                ->whereNull('client_id')
                ->whereNull('project_id')
                ->whereHas('role.permissions', static fn ($q) => $q->where('name', 'clients.view_any'))
                ->exists();

            if ($hasGlobalClientPortfolioRead) {
                return Client::query()->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            }
        }

        $query = $this->activeRoleAssignments();

        if ($roleName) {
            $query->whereHas('role', fn ($q) => $q->where('name', $roleName));
        }

        $clientIds = $query->whereNotNull('client_id')->pluck('client_id')->toArray();

        // Also include clients from project-scoped assignments
        $projectClientIds = Project::whereIn('id', $this->getAssignedProjectIds($roleName))
            ->pluck('client_id')
            ->toArray();

        return array_values(array_unique(array_filter(array_merge($clientIds, $projectClientIds))));
    }

    /**
     * Get list of project IDs assigned to this user (or ['*'] if Super Admin).
     * @return array<int|string>
     */
    public function getAssignedProjectIds(?string $roleName = null): array
    {
        if ($this->isSuperAdmin()) {
            return ['*'];
        }

        $query = $this->activeRoleAssignments();

        if ($roleName) {
            $query->whereHas('role', fn ($q) => $q->where('name', $roleName));
        }

        $assignments = $query->with('role.permissions')->get();
        $projectIds = [];

        foreach ($assignments as $assignment) {
            if ($assignment->project_id) {
                $projectIds[] = (int) $assignment->project_id;
            } elseif ($assignment->client_id) {
                // Client-level assignment grants access to all projects under that client
                $ids = Project::where('client_id', $assignment->client_id)->pluck('id')->toArray();
                $projectIds = array_merge($projectIds, $ids);
            } elseif ($roleName === null
                && $assignment->role
                && $assignment->role->permissions->contains('name', 'projects.view_any')
            ) {
                return Project::query()->pluck('id')->map(static fn ($id): int => (int) $id)->all();
            }
        }

        return array_values(array_unique(array_filter($projectIds)));
    }

    /**
     * Get repository IDs assigned to this user (or ['*'] if Super Admin).
     * @return array<int|string>
     */
    public function getAssignedRepositoryIds(): array
    {
        if ($this->isSuperAdmin()) {
            return ['*'];
        }

        return $this->activeRoleAssignments()
            ->whereNotNull('repository_id')
            ->pluck('repository_id')
            ->unique()
            ->values()
            ->toArray();
    }

    /**
     * Self-approval prevention helper.
     */
    public function canApproveWork(\Illuminate\Database\Eloquent\Model $record, string $actionType): bool
    {
        return \App\Services\ApprovalService::canApprove($this, $record, $actionType);
    }

    /**
     * Check if this user is authorized to access a given client/customer.
     */
    public function canAccessClient(int $clientId): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $assignedClientIds = $this->getAssignedClientIds();
        return in_array('*', $assignedClientIds, true) || in_array($clientId, $assignedClientIds, false);
    }

    /**
     * Get Forge team members authorized to work on a specific customer/client
     * in a fixed bounded number of queries (no per-user N+1 permission queries).
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    public static function getAuthorizedUsersForClient(int $clientId): \Illuminate\Support\Collection
    {
        $users = static::with(['activeRoleAssignments.role', 'roles'])->get();
        $clientProjectIds = Project::where('client_id', $clientId)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->flip()
            ->all();

        return $users->filter(function (User $user) use ($clientId, $clientProjectIds) {
            if ($user->is_admin) {
                return true;
            }

            $activeAssignments = $user->activeRoleAssignments;

            $hasGlobalSuperAdminRole = $activeAssignments->contains(function ($assignment) {
                $name = $assignment->role?->name;

                return $assignment->client_id === null
                    && ($name === Role::ROLE_SUPER_ADMIN || $name === 'Super Admin');
            });

            if ($hasGlobalSuperAdminRole) {
                return true;
            }

            foreach ($activeAssignments as $assignment) {
                if ($assignment->client_id !== null && (int) $assignment->client_id === $clientId) {
                    return true;
                }
                if ($assignment->project_id !== null && isset($clientProjectIds[(int) $assignment->project_id])) {
                    return true;
                }
            }

            return false;
        })->sortBy('name')->values();
    }
}
