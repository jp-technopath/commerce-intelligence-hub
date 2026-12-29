<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Console\Command;

/**
 * Strictly read-only diagnostic command evaluating staff permission readiness
 * and verifying at least one explicit active Super Admin remains before
 * applying any role cleanup. Never mutates database state.
 */
class AuditStaffPermissionsReadinessCommand extends Command
{
    protected $signature = 'mcp:audit-staff-permissions {--json : Output JSON report}';

    protected $description = 'Inspect active user roles, admin flags, and Super Admin lockout safety without modifying live permissions.';

    public function handle(): int
    {
        $users = User::query()
            ->with(['activeRoleAssignments.role', 'activeRoleAssignments.client', 'roles'])
            ->orderBy('id')
            ->get();

        $inactiveCountsByUser = UserRoleAssignment::withTrashed()
            ->where(function ($q): void {
                $q->whereNotNull('deleted_at')
                    ->orWhere('is_active', false);
            })
            ->selectRaw('user_id, COUNT(*) as cnt')
            ->groupBy('user_id')
            ->pluck('cnt', 'user_id');

        $explicitSuperAdmins = [];
        $rows = [];

        foreach ($users as $user) {
            $assignments = $user->activeRoleAssignments->map(static fn (UserRoleAssignment $a): array => [
                'id' => $a->id,
                'role' => $a->role?->name,
                'client_id' => $a->client_id,
                'client_slug' => $a->client?->slug,
                'project_id' => $a->project_id,
            ])->values()->all();

            if ($user->isSuperAdmin()) {
                $explicitSuperAdmins[] = $user->email;
            }

            $rows[] = [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'is_admin' => (bool) $user->is_admin,
                'is_super_admin_after_hardening' => $user->isSuperAdmin(),
                'is_internal_staff_after_hardening' => $user->isInternalStaff(),
                'is_client_only_after_hardening' => $user->isClientOnly(),
                'active_assignments' => $assignments,
                'historical_inactive_or_deleted_assignments' => (int) ($inactiveCountsByUser[$user->id] ?? 0),
            ];
        }

        $report = [
            'mutated' => false,
            'total_users' => count($rows),
            'explicit_super_admin_count' => count($explicitSuperAdmins),
            'explicit_super_admins' => $explicitSuperAdmins,
            'lockout_risk' => count($explicitSuperAdmins) === 0,
            'users' => $rows,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->info('Explicit Super Admins remaining after fallback removal: ' . count($explicitSuperAdmins) . ' (' . implode(', ', $explicitSuperAdmins) . ')');
        }

        return count($explicitSuperAdmins) > 0 ? self::SUCCESS : self::FAILURE;
    }
}
