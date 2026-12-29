<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuthorizationAuditLog;
use App\Models\Client;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Targeted, idempotent, reversible provisioning command for Phase 4A.1 RBAC readiness.
 *
 * Intentionally avoids running RolesAndPermissionsSeeder so unrelated roles,
 * existing permissions, and legacy is_admin -> super_admin auto-migrations
 * are never triggered in production.
 */
class ProvisionPhase4a1StaffRolesCommand extends Command
{
    public const OPERATIONS_FINANCE_PERMISSIONS = [
        'dashboard.view',
        'clients.view',
        'clients.view_any',
        'projects.view',
        'projects.view_any',
        'findings.view',
        'findings.view_any',
        'recommendations.view',
        'recommendations.view_any',
        'meetings.view',
        'meetings.view_any',
        'meetings.create',
        'meetings.update',
        'financials.view_customer',
        'financials.view_internal',
        'financials.manage_budget',
        'financials.manage_billing',
    ];

    protected $signature = 'mcp:provision-phase4a1-staff-roles
        {--apply : Persist database changes (default is read-only dry-run)}
        {--include-nour : Also transition Nour from global super_admin/is_admin to customer-scoped analyst}
        {--nour-clients=1,2,3,4,5,548 : Comma-separated client IDs for Nour analyst assignments}
        {--nick-email=nick@technopath.co : Target email for Operations & Finance role}
        {--nour-email=nour@technopath.co : Target email for least-privilege Analyst transition}
        {--rollback-file= : Reverse a previously applied JSON change record}
        {--record-out= : File path to save the reversible JSON change record}
        {--actor-id=2 : Acting Super Admin user ID for audit logs}
        {--json : Output structured JSON report}';

    protected $description = 'Safely provision operations_finance for Nick (and optionally least-privilege analyst scope for Nour) without running the full seeder.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $rollbackFile = trim((string) ($this->option('rollback-file') ?? ''));

        if ($rollbackFile !== '') {
            return $this->handleRollback($rollbackFile, $apply);
        }

        $includeNour = (bool) $this->option('include-nour');
        $nickEmail = strtolower(trim((string) $this->option('nick-email')));
        $nourEmail = strtolower(trim((string) $this->option('nour-email')));
        $actorId = (int) $this->option('actor-id');

        $nick = User::query()->where('email', $nickEmail)->first();
        if (! $nick instanceof User) {
            $this->error("Target user [{$nickEmail}] was not found.");

            return self::FAILURE;
        }

        $actor = User::query()->find($actorId);

        $permissionsByName = Permission::query()
            ->whereIn('name', self::OPERATIONS_FINANCE_PERMISSIONS)
            ->pluck('id', 'name')
            ->all();

        $missingPermissions = array_values(array_diff(
            self::OPERATIONS_FINANCE_PERMISSIONS,
            array_keys($permissionsByName),
        ));

        if ($missingPermissions !== []) {
            $this->error('Missing prerequisite permission rows: ' . implode(', ', $missingPermissions));

            return self::FAILURE;
        }

        $existingOpsRole = Role::query()
            ->where('name', Role::ROLE_OPERATIONS_FINANCE)
            ->orWhere('name', 'Operations & Finance')
            ->with('permissions:id,name')
            ->first();

        $opsDescription = 'Internal agency operations, finance, budgeting, billing review, meetings, and executive reporting without engineering, integration-credential, or MCP write access.';
        $prevOpsPermissions = $existingOpsRole
            ? $existingOpsRole->permissions->pluck('name')->sort()->values()->all()
            : [];
        $targetOpsPermissions = collect(self::OPERATIONS_FINANCE_PERMISSIONS)->sort()->values()->all();

        $nickExistingOps = $existingOpsRole
            ? UserRoleAssignment::query()
                ->where('user_id', $nick->id)
                ->where('role_id', $existingOpsRole->id)
                ->whereNull('client_id')
                ->whereNull('project_id')
                ->currentlyActive()
                ->first()
            : null;

        $nourPlan = null;
        $nour = null;
        $nourClientIds = [];

        if ($includeNour) {
            $nour = User::query()->where('email', $nourEmail)->first();
            if (! $nour instanceof User) {
                $this->error("Target user [{$nourEmail}] was not found.");

                return self::FAILURE;
            }

            $analystRole = Role::query()->where('name', Role::ROLE_ANALYST)->first();
            if (! $analystRole instanceof Role) {
                $this->error('Prerequisite role [analyst] was not found.');

                return self::FAILURE;
            }

            $requestedIds = array_values(array_unique(array_filter(array_map(
                static fn (string $v): int => (int) trim($v),
                explode(',', (string) $this->option('nour-clients')),
            ), static fn (int $id): bool => $id > 0)));

            $validClients = Client::query()
                ->whereIn('id', $requestedIds)
                ->orderBy('id')
                ->get(['id', 'slug', 'name']);

            if ($validClients->count() !== count($requestedIds)) {
                $foundIds = $validClients->pluck('id')->all();
                $missingIds = array_values(array_diff($requestedIds, $foundIds));
                $this->error('Unknown client ID(s) in --nour-clients: ' . implode(', ', $missingIds));

                return self::FAILURE;
            }

            $nourClientIds = $validClients->pluck('id')->map(static fn ($id): int => (int) $id)->all();

            $nourActiveGlobalSa = UserRoleAssignment::query()
                ->where('user_id', $nour->id)
                ->whereNull('client_id')
                ->currentlyActive()
                ->whereHas('role', static fn ($q) => $q->whereIn('name', [Role::ROLE_SUPER_ADMIN, 'Super Admin']))
                ->get(['id', 'role_id', 'notes']);

            $nourExistingAnalystClientIds = UserRoleAssignment::query()
                ->where('user_id', $nour->id)
                ->where('role_id', $analystRole->id)
                ->whereNull('project_id')
                ->whereIn('client_id', $nourClientIds)
                ->currentlyActive()
                ->pluck('client_id')
                ->map(static fn ($id): int => (int) $id)
                ->all();

            $nourMissingAnalystClients = $validClients
                ->reject(static fn (Client $c): bool => in_array((int) $c->id, $nourExistingAnalystClientIds, true))
                ->map(static fn (Client $c): array => ['client_id' => (int) $c->id, 'slug' => $c->slug, 'name' => $c->name])
                ->values()
                ->all();

            $nourPlan = [
                'user_id' => (int) $nour->id,
                'email' => $nour->email,
                'previous_is_admin' => (bool) $nour->is_admin,
                'target_is_admin' => false,
                'super_admin_assignments_to_deactivate' => $nourActiveGlobalSa->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
                'target_analyst_client_ids' => $nourClientIds,
                'existing_analyst_client_ids' => $nourExistingAnalystClientIds,
                'analyst_assignments_to_create' => $nourMissingAnalystClients,
                'preserved_non_super_admin_assignments' => UserRoleAssignment::query()
                    ->where('user_id', $nour->id)
                    ->currentlyActive()
                    ->with(['role:id,name', 'client:id,slug'])
                    ->whereHas('role', static fn ($q) => $q->whereNotIn('name', [Role::ROLE_SUPER_ADMIN, 'Super Admin']))
                    ->get()
                    ->map(static fn (UserRoleAssignment $a): array => [
                        'id' => (int) $a->id,
                        'role' => $a->role?->name,
                        'client_id' => $a->client_id,
                        'client_slug' => $a->client?->slug,
                    ])
                    ->values()
                    ->all(),
            ];
        }

        $changeRecord = [
            'schema' => 'forge_rbac_change_record_v1',
            'applied' => false,
            'timestamp' => now()->toIso8601String(),
            'actor_user_id' => $actor?->id,
            'operations_finance_role' => [
                'role_id' => $existingOpsRole?->id,
                'existed_before' => $existingOpsRole !== null,
                'previous_name' => $existingOpsRole?->name,
                'previous_description' => $existingOpsRole?->description,
                'previous_permissions' => $prevOpsPermissions,
                'target_permissions' => $targetOpsPermissions,
                'needs_role_create' => $existingOpsRole === null,
                'needs_permission_sync' => $existingOpsRole === null || $prevOpsPermissions !== $targetOpsPermissions || $existingOpsRole->description !== $opsDescription,
            ],
            'nick_assignment' => [
                'user_id' => (int) $nick->id,
                'email' => $nick->email,
                'existing_active_assignment_id' => $nickExistingOps?->id,
                'created_assignment_id' => null,
                'needs_create' => $nickExistingOps === null,
            ],
            'nour_transition' => $nourPlan === null ? null : [
                ...$nourPlan,
                'created_analyst_assignment_ids' => [],
            ],
        ];

        if ($apply) {
            DB::transaction(function () use (
                &$changeRecord,
                $permissionsByName,
                $opsDescription,
                $nick,
                $includeNour,
                $nour,
                $nourClientIds,
                $actor,
                $actorId
            ): void {
                $role = Role::query()
                    ->where('name', Role::ROLE_OPERATIONS_FINANCE)
                    ->orWhere('name', 'Operations & Finance')
                    ->first();

                if (! $role) {
                    $role = Role::create([
                        'name' => Role::ROLE_OPERATIONS_FINANCE,
                        'description' => $opsDescription,
                    ]);
                } else {
                    $role->update([
                        'name' => Role::ROLE_OPERATIONS_FINANCE,
                        'description' => $opsDescription,
                    ]);
                }

                $changeRecord['operations_finance_role']['role_id'] = (int) $role->id;

                $permissionIds = array_values(array_map(
                    static fn (string $perm): int => (int) $permissionsByName[$perm],
                    self::OPERATIONS_FINANCE_PERMISSIONS,
                ));
                $role->permissions()->sync($permissionIds);

                $existingAssignment = UserRoleAssignment::query()
                    ->where('user_id', $nick->id)
                    ->where('role_id', $role->id)
                    ->whereNull('client_id')
                    ->whereNull('project_id')
                    ->currentlyActive()
                    ->first();

                if (! $existingAssignment) {
                    $createdNick = UserRoleAssignment::create([
                        'user_id' => $nick->id,
                        'role_id' => $role->id,
                        'client_id' => null,
                        'project_id' => null,
                        'created_by' => $actor?->id,
                        'is_active' => true,
                        'notes' => 'Phase 4A.1 targeted Operations & Finance provisioning.',
                    ]);
                    $changeRecord['nick_assignment']['created_assignment_id'] = (int) $createdNick->id;

                    AuthorizationAuditLog::record(
                        targetUser: $nick,
                        action: 'phase4a1_role_assigned',
                        actor: $actor,
                        role: $role,
                        changes: ['role' => Role::ROLE_OPERATIONS_FINANCE, 'client_id' => null],
                    );
                }

                if ($includeNour && $nour instanceof User) {
                    $analystRole = Role::query()->where('name', Role::ROLE_ANALYST)->firstOrFail();

                    foreach ($nourClientIds as $cid) {
                        $exists = UserRoleAssignment::query()
                            ->where('user_id', $nour->id)
                            ->where('role_id', $analystRole->id)
                            ->where('client_id', $cid)
                            ->whereNull('project_id')
                            ->currentlyActive()
                            ->exists();

                        if (! $exists) {
                            $createdAnalyst = UserRoleAssignment::create([
                                'user_id' => $nour->id,
                                'role_id' => $analystRole->id,
                                'client_id' => $cid,
                                'project_id' => null,
                                'created_by' => $actor?->id,
                                'is_active' => true,
                                'notes' => 'Phase 4A.1 least-privilege customer-scoped analyst transition.',
                            ]);
                            $changeRecord['nour_transition']['created_analyst_assignment_ids'][] = (int) $createdAnalyst->id;

                            AuthorizationAuditLog::record(
                                targetUser: $nour,
                                action: 'phase4a1_scoped_analyst_assigned',
                                actor: $actor,
                                role: $analystRole,
                                client: Client::query()->find($cid),
                            );
                        }
                    }

                    // Remove legacy global is_admin flag and deactivate global super_admin assignment while keeping at least one other Super Admin active.
                    $saAssignments = UserRoleAssignment::query()
                        ->where('user_id', $nour->id)
                        ->whereNull('client_id')
                        ->currentlyActive()
                        ->whereHas('role', static fn ($q) => $q->whereIn('name', [Role::ROLE_SUPER_ADMIN, 'Super Admin']))
                        ->with('role')
                        ->get();

                    if ($nour->is_admin) {
                        $nour->is_admin = false;
                        $nour->save();
                    }

                    foreach ($saAssignments as $saRow) {
                        $saRow->deactivate($actor?->id ?? $actorId, 'Phase 4A.1 least-privilege transition from super_admin to scoped analyst.');
                        AuthorizationAuditLog::record(
                            targetUser: $nour,
                            action: 'phase4a1_super_admin_removed',
                            actor: $actor,
                            role: $saRow->role,
                            changes: ['deactivated_assignment_id' => (int) $saRow->id],
                        );
                    }
                }

                User::assertRemainsAtLeastOneSuperAdmin();
            });

            $changeRecord['applied'] = true;
            $recordOut = trim((string) ($this->option('record-out') ?? ''));
            if ($recordOut !== '') {
                file_put_contents($recordOut, json_encode($changeRecord, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL);
            }
        }

        if ($this->option('json')) {
            $this->line(json_encode($changeRecord, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $modeLabel = $apply ? 'APPLIED' : 'DRY-RUN (NO CHANGES WRITTEN)';
            $this->info("[{$modeLabel}] operations_finance role + Nick assignment prepared" . ($includeNour ? ' + Nour least-privilege transition.' : '.'));
        }

        return self::SUCCESS;
    }

    private function handleRollback(string $rollbackFile, bool $apply): int
    {
        if (! is_file($rollbackFile)) {
            $this->error("Rollback change record not found: {$rollbackFile}");

            return self::FAILURE;
        }

        $record = json_decode((string) file_get_contents($rollbackFile), true);
        if (! is_array($record) || ($record['schema'] ?? null) !== 'forge_rbac_change_record_v1') {
            $this->error('Invalid reversible change record format.');

            return self::FAILURE;
        }

        $actorId = (int) ($this->option('actor-id') ?: ($record['actor_user_id'] ?? 2));
        $actor = User::query()->find($actorId);

        if ($apply) {
            DB::transaction(function () use ($record, $actor, $actorId): void {
                // 1. Reverse Nour transition if present.
                $nourData = is_array($record['nour_transition'] ?? null) ? $record['nour_transition'] : null;
                if ($nourData !== null) {
                    $nour = User::query()->find((int) $nourData['user_id']);
                    if ($nour instanceof User) {
                        foreach ((array) ($nourData['super_admin_assignments_to_deactivate'] ?? []) as $saId) {
                            $saRow = UserRoleAssignment::query()->find((int) $saId);
                            if ($saRow && ! $saRow->is_active) {
                                $saRow->update([
                                    'is_active' => true,
                                    'deactivated_at' => null,
                                    'deactivated_by' => null,
                                ]);
                            }
                        }

                        if (! empty($nourData['previous_is_admin']) && ! $nour->is_admin) {
                            $nour->is_admin = true;
                            $nour->save();
                        }

                        foreach ((array) ($nourData['created_analyst_assignment_ids'] ?? []) as $aId) {
                            $row = UserRoleAssignment::query()->find((int) $aId);
                            if ($row && $row->is_active) {
                                $row->deactivate($actor?->id ?? $actorId, 'Rollback of Phase 4A.1 scoped analyst assignment.');
                            }
                        }

                        AuthorizationAuditLog::record(
                            targetUser: $nour,
                            action: 'phase4a1_nour_transition_rolled_back',
                            actor: $actor,
                        );
                    }
                }

                // 2. Deactivate newly created Nick operations_finance assignment.
                $nickCreatedId = $record['nick_assignment']['created_assignment_id'] ?? null;
                if ($nickCreatedId !== null) {
                    $nickRow = UserRoleAssignment::query()->find((int) $nickCreatedId);
                    if ($nickRow && $nickRow->is_active) {
                        $nickRow->deactivate($actor?->id ?? $actorId, 'Rollback of Phase 4A.1 operations_finance assignment.');
                    }
                }

                // 3. Restore operations_finance role permissions (or remove newly created role if unused).
                $roleData = is_array($record['operations_finance_role'] ?? null) ? $record['operations_finance_role'] : null;
                if ($roleData !== null && ! empty($roleData['role_id'])) {
                    $role = Role::query()->find((int) $roleData['role_id']);
                    if ($role instanceof Role) {
                        if (empty($roleData['existed_before'])) {
                            $hasRemainingActive = UserRoleAssignment::query()
                                ->where('role_id', $role->id)
                                ->currentlyActive()
                                ->exists();
                            if (! $hasRemainingActive) {
                                $role->permissions()->detach();
                                if (! UserRoleAssignment::withTrashed()->where('role_id', $role->id)->exists()) {
                                    $role->delete();
                                }
                            }
                        } else {
                            $prevPermIds = Permission::query()
                                ->whereIn('name', (array) ($roleData['previous_permissions'] ?? []))
                                ->pluck('id')
                                ->all();
                            $role->permissions()->sync($prevPermIds);
                        }
                    }
                }

                User::assertRemainsAtLeastOneSuperAdmin();
            });
        }

        $out = [
            'schema' => 'forge_rbac_rollback_result_v1',
            'rolled_back' => $apply,
            'source_record_timestamp' => $record['timestamp'] ?? null,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->info($apply ? 'Phase 4A.1 role changes rolled back cleanly.' : '[DRY-RUN] Rollback plan validated.');
        }

        return self::SUCCESS;
    }
}
