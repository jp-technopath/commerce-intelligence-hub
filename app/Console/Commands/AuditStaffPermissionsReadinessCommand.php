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
            ->where(function ($q): void {
                $q->where('is_admin', true)
                    ->orWhereHas('activeRoleAssignments')
                    ->orWhere('email', 'like', '%@technopath.%');
            })
            ->orderBy('id')
            ->get();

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
                'active_assignments' => $assignments,
            ];
        }

        $report = [
            'mutated' => false,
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
