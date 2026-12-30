<?php

declare(strict_types=1);

namespace App\Services\MeetingAgent;

use App\Models\Client;
use App\Models\ClientMeeting;
use App\Models\MeetingActionItem;
use App\Models\User;
use App\Services\VisibilityService;
use Illuminate\Database\Eloquent\Builder;

class MeetingAuthorizationService
{
    /**
     * Explicit customer-sharing check: requires customer assignment (`client_id`),
     * `is_customer_visible = true`, explicit `customer_visible` classification,
     * and absence of private/confidential restrictions. Defaults to false on null/inconsistent state.
     */
    public function isCustomerSharedState(ClientMeeting $meeting): bool
    {
        if ($meeting->client_id === null || (int) $meeting->client_id <= 0) {
            return false;
        }

        if ((bool) $meeting->is_customer_visible !== true) {
            return false;
        }

        if ($meeting->isRestrictedPrivateClassification()) {
            return false;
        }

        $classification = strtolower(trim((string) ($meeting->visibility_classification ?? '')));

        return $classification === VisibilityService::CLASSIFICATION_CUSTOMER_VISIBLE;
    }

    /**
     * Apply the mandatory customer-sharing invariant at query level.
     */
    public function applyCustomerSharedScope(Builder $query, string $table = 'client_meetings'): Builder
    {
        return $query
            ->whereNotNull("{$table}.client_id")
            ->where("{$table}.client_id", '>', 0)
            ->where("{$table}.is_customer_visible", true)
            ->whereRaw("LOWER(TRIM(COALESCE({$table}.visibility_classification, ''))) = ?", [
                VisibilityService::CLASSIFICATION_CUSTOMER_VISIBLE,
            ]);
    }

    /**
     * Determine whether an actor can view any meeting index/resource.
     * External users must have at least one explicitly assigned client with `meetings.view`.
     */
    public function canViewAny(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        if ($user->isInternalStaff()) {
            return $user->hasPermission('meetings.view_any')
                || $user->hasPermission('meetings.view')
                || ClientMeeting::query()->where('internal_owner_id', $user->id)->exists();
        }

        return $this->permittedExternalClientIds($user) !== [];
    }

    /**
     * Single canonical visibility rule for a meeting record across policies, resources, and widgets.
     */
    public function canView(?User $user, ClientMeeting $meeting): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        $isInternal = $user->isInternalStaff();

        // Ownership exception applies EXCLUSIVELY to authorized internal staff.
        if ($isInternal && $meeting->internal_owner_id !== null && (int) $meeting->internal_owner_id === (int) $user->id) {
            return true;
        }

        if ($meeting->isRestrictedPrivateClassification()) {
            return false;
        }

        if ($meeting->client_id !== null) {
            $clientId = (int) $meeting->client_id;
            if ($clientId <= 0) {
                return false;
            }

            $assignedClientIds = $user->getAssignedClientIds();
            $isAssigned = in_array('*', $assignedClientIds, true)
                || in_array($clientId, array_map('intval', $assignedClientIds), true);

            if (! $isAssigned || ! $user->hasPermission('meetings.view', $clientId)) {
                return false;
            }

            if ($isInternal) {
                return true;
            }

            return $this->isCustomerSharedState($meeting);
        }

        if (! $isInternal) {
            return false;
        }

        if (! $user->hasPermission('meetings.view') && ! $user->hasPermission('meetings.view_any')) {
            return false;
        }

        $classification = strtolower(trim((string) ($meeting->visibility_classification ?? 'internal')));
        if ($classification !== '' && $classification !== VisibilityService::CLASSIFICATION_INTERNAL) {
            return false;
        }

        return $meeting->hasVerifiedInternalParticipant($user);
    }

    /**
     * Query-level equivalent of `canView()`.
     */
    public function applyVisibleToScope(Builder $query, User $user): Builder
    {
        if ($user->isSuperAdmin()) {
            return $query;
        }

        $isInternal = $user->isInternalStaff();

        if (! $isInternal) {
            $permittedClientIds = $this->permittedExternalClientIds($user);
            if ($permittedClientIds === []) {
                return $query->whereRaw('1 = 0');
            }

            return $query->where(function (Builder $clientQ) use ($permittedClientIds): void {
                $clientQ->whereIn('client_meetings.client_id', $permittedClientIds);
                $this->applyCustomerSharedScope($clientQ, 'client_meetings');
            });
        }

        $hasViewPermission = $user->hasPermission('meetings.view') || $user->hasPermission('meetings.view_any');
        $permittedClientIds = [];
        if ($hasViewPermission) {
            $assignedRaw = array_diff($user->getAssignedClientIds(), ['*']);
            $permittedClientIds = array_values(array_filter(
                array_unique(array_map('intval', $assignedRaw)),
                static fn (int $cid): bool => $cid > 0 && $user->hasPermission('meetings.view', $cid),
            ));
        }

        $userEmail = $hasViewPermission ? strtolower(trim((string) ($user->email ?? ''))) : '';
        $driver = $query->getConnection()->getDriverName();

        return $query->where(function (Builder $q) use ($user, $permittedClientIds, $userEmail, $driver): void {
            // 1. Explicit internal owner visibility (internal staff only; never scanned_by_user_id)
            $q->where('client_meetings.internal_owner_id', $user->id);

            // 2. Assigned customer visibility for internal staff (excluding private/confidential)
            if ($permittedClientIds !== []) {
                $q->orWhere(function (Builder $clientQ) use ($permittedClientIds): void {
                    $clientQ->whereIn('client_meetings.client_id', $permittedClientIds)
                        ->where(function (Builder $visQ): void {
                            $visQ->whereNull('client_meetings.visibility_classification')
                                ->orWhereRaw("LOWER(TRIM(client_meetings.visibility_classification)) NOT IN ('private', 'confidential')");
                        });
                });
            }

            // 3. Verified internal participant on unmapped non-private internal meetings
            if ($userEmail !== '') {
                $q->orWhere(function (Builder $partQ) use ($userEmail, $driver): void {
                    $partQ->whereNull('client_meetings.client_id')
                        ->where(function (Builder $visQ): void {
                            $visQ->whereNull('client_meetings.visibility_classification')
                                ->orWhereRaw("LOWER(TRIM(client_meetings.visibility_classification)) = 'internal'");
                        });

                    if ($driver === 'sqlite') {
                        $partQ->whereRaw(
                            "client_meetings.internal_attendees IS NOT NULL AND json_valid(client_meetings.internal_attendees) AND EXISTS (
                                SELECT 1 FROM json_each(client_meetings.internal_attendees)
                                WHERE LOWER(TRIM(COALESCE(
                                    CASE WHEN json_each.type = 'object' THEN json_extract(json_each.value, '$.email')
                                         WHEN json_each.type = 'text' THEN json_each.value
                                         ELSE NULL END,
                                    ''
                                ))) = ?
                            )",
                            [$userEmail]
                        );
                    } else {
                        $partQ->whereRaw(
                            "client_meetings.internal_attendees IS NOT NULL AND JSON_VALID(client_meetings.internal_attendees) AND (
                                JSON_CONTAINS(CAST(LOWER(CAST(client_meetings.internal_attendees AS CHAR)) AS JSON), JSON_OBJECT('email', ?))
                                OR JSON_CONTAINS(CAST(LOWER(CAST(client_meetings.internal_attendees AS CHAR)) AS JSON), JSON_QUOTE(?))
                            )",
                            [$userEmail, $userEmail]
                        );
                    }
                });
            }
        });
    }

    /**
     * Internal summaries, notes, transcripts, drafts, and Jira links are strictly for internal staff.
     */
    public function canViewInternalContent(?User $user, ClientMeeting $meeting): bool
    {
        return $user instanceof User
            && $user->isInternalStaff()
            && $this->canView($user, $meeting);
    }

    /**
     * Pre-meeting status emails are visible externally only when the parent meeting is authorized
     * and the email was explicitly sent with non-empty body content.
     */
    public function canViewCustomerSentPrep(?User $user, ClientMeeting $meeting): bool
    {
        if (! $this->canView($user, $meeting) || ! $meeting->prep) {
            return false;
        }

        if ($user->isInternalStaff()) {
            return true;
        }

        return $meeting->prep->email_sent_at !== null
            && filled($meeting->prep->effectiveBody());
    }

    /**
     * Post-meeting follow-up emails are visible externally only when the parent meeting is authorized
     * and the email was explicitly sent with non-empty body content.
     */
    public function canViewCustomerSentFollowUp(?User $user, ClientMeeting $meeting): bool
    {
        if (! $this->canView($user, $meeting) || ! $meeting->followUp) {
            return false;
        }

        if ($user->isInternalStaff()) {
            return true;
        }

        return $meeting->followUp->email_sent_at !== null
            && filled($meeting->followUp->effectiveBody());
    }

    /**
     * Query of meeting action items visible to the given user (never bypassing parent meeting access).
     */
    public function visibleActionItemsQuery(?User $user, ClientMeeting $meeting): Builder
    {
        if (! $this->canView($user, $meeting)) {
            return MeetingActionItem::query()->whereRaw('1 = 0');
        }

        $query = $meeting->actionItems()->getQuery();
        if (! $user->isInternalStaff()) {
            $query->where('is_customer_facing', true);
        }

        return $query;
    }

    /**
     * Resolve the active portal client ID strictly within the user's authorized scope.
     */
    public function resolveAuthorizedPortalClientId(?User $user): ?int
    {
        if (! $user instanceof User) {
            return null;
        }

        $sessionClientId = session('current_client_id');

        if ($user->isSuperAdmin()) {
            if (is_numeric($sessionClientId) && (int) $sessionClientId > 0) {
                return (int) $sessionClientId;
            }

            $defaultId = Client::external()->orderBy('name')->value('id')
                ?? Client::query()->orderBy('id')->value('id');

            return $defaultId ? (int) $defaultId : null;
        }

        $assignedIds = array_values(array_filter(
            array_unique(array_map('intval', array_diff($user->getAssignedClientIds(), ['*']))),
            static fn (int $id): bool => $id > 0,
        ));

        if ($assignedIds === []) {
            return null;
        }

        if (is_numeric($sessionClientId) && in_array((int) $sessionClientId, $assignedIds, true)) {
            return (int) $sessionClientId;
        }

        return $assignedIds[0];
    }

    /**
     * @return list<int>
     */
    public function permittedExternalClientIds(User $user): array
    {
        $assignedRaw = array_diff($user->getAssignedClientIds(), ['*']);

        return array_values(array_filter(
            array_unique(array_map('intval', $assignedRaw)),
            static fn (int $cid): bool => $cid > 0 && $user->hasPermission('meetings.view', $cid),
        ));
    }
}
