<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AuthorizationAuditLog;
use App\Models\ClientMeeting;
use App\Models\CustomerAttentionItem;
use App\Models\MeetingActionItem;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Targeted, idempotent, reversible containment command for external customer meeting visibility:
 * 1. Quarantines unauthorized `meeting_action_item` attention items without deleting rows or source evidence.
 * 2. Temporarily deactivates active test assignments (#10–#15) on personal test account `user_id = 6`
 *    (`jeanpaulhanna@gmail.com`) while preserving audit history and never touching `user_id = 2`.
 */
class RemediateCustomerMeetingAuthorizationCommand extends Command
{
    protected $signature = 'forge:remediate-meeting-authorization
        {--apply : Persist database changes (default is read-only dry-run)}
        {--rollback-file= : Restore from a previously saved JSON change record}
        {--record-out= : File path to write reversible JSON snapshot}
        {--actor-id=2 : Acting Super Admin user ID for audit trail}
        {--test-user-id=6 : Target personal test user ID (never user_id 2)}
        {--json : Output structured JSON without confidential meeting content}';

    protected $description = 'Safely quarantine unauthorized meeting attention items and temporarily deactivate personal test account user_id=6 assignments.';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $rollbackFile = trim((string) ($this->option('rollback-file') ?? ''));

        if ($rollbackFile !== '') {
            return $this->handleRollback($rollbackFile, $apply);
        }

        $actorId = (int) $this->option('actor-id');
        $testUserId = (int) $this->option('test-user-id');

        if ($testUserId === 2) {
            $this->error('Refusing to modify primary Super Admin account user_id=2.');

            return self::FAILURE;
        }

        $actor = User::query()->find($actorId)
            ?? User::query()->where('is_admin', true)->orderBy('id')->first();

        $testUser = User::query()->find($testUserId);
        if (! $testUser instanceof User) {
            $this->error("Personal test account user_id={$testUserId} was not found.");

            return self::FAILURE;
        }

        if ($testUserId === 6 && strtolower(trim((string) $testUser->email)) !== 'jeanpaulhanna@gmail.com') {
            $this->error("Unexpected email [{$testUser->email}] on user_id=6; aborting safely.");

            return self::FAILURE;
        }

        $primaryAccount = User::query()->find(2);
        $primaryBefore = $primaryAccount ? [
            'id' => (int) $primaryAccount->id,
            'email' => (string) $primaryAccount->email,
            'is_admin' => (bool) $primaryAccount->is_admin,
            'active_assignment_ids' => $primaryAccount->activeRoleAssignments()->pluck('id')->map(fn ($id) => (int) $id)->all(),
        ] : null;

        // 1. Identify active assignments on personal test account user_id=6
        $activeTestAssignments = UserRoleAssignment::query()
            ->with('role:id,name')
            ->where('user_id', $testUser->id)
            ->where('is_active', true)
            ->orderBy('id')
            ->get();

        $assignmentSnapshot = $activeTestAssignments->map(static fn (UserRoleAssignment $a): array => [
            'id' => (int) $a->id,
            'user_id' => (int) $a->user_id,
            'role_id' => (int) $a->role_id,
            'role_name' => $a->role?->name,
            'client_id' => $a->client_id !== null ? (int) $a->client_id : null,
            'project_id' => $a->project_id !== null ? (int) $a->project_id : null,
            'is_active' => (bool) $a->is_active,
            'deactivated_at' => $a->deactivated_at?->toIso8601String(),
            'deactivated_by' => $a->deactivated_by !== null ? (int) $a->deactivated_by : null,
            'notes' => $a->notes,
        ])->values()->all();

        // 2. Identify unauthorized `meeting_action_item` attention items without disclosing confidential text
        $candidateAttention = CustomerAttentionItem::query()
            ->where('source_type', 'meeting_action_item')
            ->where('category', '!=', CustomerAttentionItem::QUARANTINED_MEETING_CATEGORY)
            ->orderBy('id')
            ->get();

        $actionItemIds = $candidateAttention
            ->pluck('source_id')
            ->filter()
            ->map(static fn ($id): int => (int) $id)
            ->unique()
            ->values()
            ->all();

        $actionItemsById = $actionItemIds === []
            ? collect()
            : MeetingActionItem::with('meeting')->whereIn('id', $actionItemIds)->get()->keyBy('id');

        $unauthorizedAttention = $candidateAttention->filter(static function (CustomerAttentionItem $att) use ($actionItemsById): bool {
            $item = $att->source_id !== null ? $actionItemsById->get((int) $att->source_id) : null;
            $meeting = $item?->meeting;

            if (! $item instanceof MeetingActionItem || ! $meeting instanceof ClientMeeting) {
                return true;
            }

            if ((int) $meeting->client_id !== (int) $att->client_id) {
                return true;
            }

            if (! $item->is_customer_facing) {
                return true;
            }

            return ! $meeting->isCustomerShared();
        })->values();

        // Never log or output confidential meeting titles/descriptions; store only non-sensitive metadata for rollback
        $attentionSnapshot = $unauthorizedAttention->map(static fn (CustomerAttentionItem $att): array => [
            'id' => (int) $att->id,
            'client_id' => (int) $att->client_id,
            'source_type' => (string) $att->source_type,
            'source_id' => $att->source_id !== null ? (string) $att->source_id : null,
            'category' => (string) $att->category,
            'severity' => (string) $att->severity,
            'is_resolved' => (bool) $att->is_resolved,
            'resolved_at' => $att->resolved_at?->toIso8601String(),
        ])->all();

        $quarantineCountsByClient = $unauthorizedAttention
            ->groupBy('client_id')
            ->map(static fn ($group): int => $group->count())
            ->toArray();

        if ($apply) {
            User::assertRemainsAtLeastOneSuperAdmin(excludingUserId: $testUser->id);

            DB::transaction(function () use ($activeTestAssignments, $unauthorizedAttention, $testUser, $actor, $quarantineCountsByClient): void {
                foreach ($activeTestAssignments as $assignment) {
                    $assignment->deactivate(
                        $actor?->id,
                        'Temporarily deactivated during Phase 4A.1 customer meeting authorization remediation.'
                    );
                }

                if ($activeTestAssignments->isNotEmpty()) {
                    AuthorizationAuditLog::record(
                        targetUser: $testUser,
                        action: 'personal_test_account_deactivated',
                        actor: $actor,
                        changes: [
                            'deactivated_assignment_ids' => $activeTestAssignments->pluck('id')->map(fn ($id) => (int) $id)->all(),
                            'client_ids' => $activeTestAssignments->pluck('client_id')->filter()->map(fn ($id) => (int) $id)->values()->all(),
                            'roles' => $activeTestAssignments->map(fn ($a) => $a->role?->name)->filter()->unique()->values()->all(),
                        ]
                    );
                }

                foreach ($unauthorizedAttention as $att) {
                    $att->update([
                        'category' => CustomerAttentionItem::QUARANTINED_MEETING_CATEGORY,
                        'is_resolved' => true,
                        'resolved_at' => $att->resolved_at ?? now(),
                    ]);
                }

                if ($unauthorizedAttention->isNotEmpty() && ($actor instanceof User || $testUser instanceof User)) {
                    AuthorizationAuditLog::record(
                        targetUser: $actor ?? $testUser,
                        action: 'unauthorized_meeting_attention_items_quarantined',
                        actor: $actor,
                        changes: [
                            'quarantined_attention_item_ids' => $unauthorizedAttention->pluck('id')->map(fn ($id) => (int) $id)->all(),
                            'quarantined_count' => $unauthorizedAttention->count(),
                            'counts_by_client_id' => $quarantineCountsByClient,
                            'quarantine_category' => CustomerAttentionItem::QUARANTINED_MEETING_CATEGORY,
                        ]
                    );
                }
            });
        }

        $record = [
            'mode' => $apply ? 'applied' : 'dry_run',
            'executed_at' => now()->toIso8601String(),
            'actor_id' => $actor?->id,
            'primary_account_preserved' => $primaryBefore,
            'personal_test_account' => [
                'user_id' => (int) $testUser->id,
                'email' => (string) $testUser->email,
                'assignments_deactivated_count' => count($assignmentSnapshot),
                'assignments_before' => $assignmentSnapshot,
            ],
            'attention_items' => [
                'quarantined_count' => count($attentionSnapshot),
                'counts_by_client_id' => $quarantineCountsByClient,
                'quarantine_category' => CustomerAttentionItem::QUARANTINED_MEETING_CATEGORY,
                'rows_before' => $attentionSnapshot,
            ],
        ];

        $recordOut = trim((string) ($this->option('record-out') ?? ''));
        if ($recordOut !== '') {
            $dir = dirname($recordOut);
            if (! File::exists($dir)) {
                File::makeDirectory($dir, 0755, true);
            }
            File::put($recordOut, json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        }

        if ($this->option('json')) {
            $this->line(json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->info(sprintf(
                '[%s] Deactivated %d assignment(s) on user_id=%d; quarantined %d unauthorized meeting attention item(s).',
                $apply ? 'APPLIED' : 'DRY-RUN',
                count($assignmentSnapshot),
                $testUser->id,
                count($attentionSnapshot)
            ));
        }

        return self::SUCCESS;
    }

    private function handleRollback(string $rollbackFile, bool $apply): int
    {
        if (! File::exists($rollbackFile)) {
            $this->error("Rollback record not found: {$rollbackFile}");

            return self::FAILURE;
        }

        $payload = json_decode((string) File::get($rollbackFile), true);
        if (! is_array($payload)) {
            $this->error('Invalid JSON in rollback record.');

            return self::FAILURE;
        }

        $actorId = (int) $this->option('actor-id');
        $actor = User::query()->find($actorId)
            ?? User::query()->where('is_admin', true)->orderBy('id')->first();

        $assignmentsBefore = (array) ($payload['personal_test_account']['assignments_before'] ?? []);
        $attentionBefore = (array) ($payload['attention_items']['rows_before'] ?? []);
        $testUserId = (int) ($payload['personal_test_account']['user_id'] ?? 6);

        if ($testUserId === 2) {
            $this->error('Refusing rollback targeting user_id=2.');

            return self::FAILURE;
        }

        if ($apply) {
            DB::transaction(function () use ($assignmentsBefore, $attentionBefore, $testUserId, $actor): void {
                foreach ($assignmentsBefore as $row) {
                    $assignment = UserRoleAssignment::withTrashed()->find((int) ($row['id'] ?? 0));
                    if (! $assignment) {
                        continue;
                    }

                    $assignment->update([
                        'is_active' => (bool) ($row['is_active'] ?? true),
                        'deactivated_at' => $row['deactivated_at'] ?? null,
                        'deactivated_by' => $row['deactivated_by'] ?? null,
                        'notes' => $row['notes'] ?? null,
                    ]);
                }

                foreach ($attentionBefore as $row) {
                    $att = CustomerAttentionItem::query()->find((int) ($row['id'] ?? 0));
                    if (! $att) {
                        continue;
                    }

                    $att->update([
                        'category' => (string) ($row['category'] ?? 'customer_action_item'),
                        'is_resolved' => (bool) ($row['is_resolved'] ?? false),
                        'resolved_at' => $row['resolved_at'] ?? null,
                    ]);
                }

                $targetUser = User::query()->find($testUserId) ?? $actor;
                if ($targetUser instanceof User) {
                    AuthorizationAuditLog::record(
                        targetUser: $targetUser,
                        action: 'customer_meeting_remediation_rolled_back',
                        actor: $actor,
                        changes: [
                            'restored_assignment_ids' => array_column($assignmentsBefore, 'id'),
                            'restored_attention_item_ids' => array_column($attentionBefore, 'id'),
                        ]
                    );
                }
            });
        }

        $result = [
            'mode' => $apply ? 'rolled_back' : 'rollback_dry_run',
            'restored_assignments_count' => count($assignmentsBefore),
            'restored_attention_items_count' => count($attentionBefore),
        ];

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->info(sprintf(
                '[%s] Restored %d assignment(s) and %d attention item(s).',
                $apply ? 'ROLLED BACK' : 'ROLLBACK DRY-RUN',
                count($assignmentsBefore),
                count($attentionBefore)
            ));
        }

        return self::SUCCESS;
    }
}
