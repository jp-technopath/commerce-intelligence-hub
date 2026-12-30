<?php

namespace App\Policies;

use App\Models\ClientMeeting;
use App\Models\User;

class ClientMeetingPolicy
{
    public function viewAny(User $user): bool
    {
        return app(\App\Services\MeetingAgent\MeetingAuthorizationService::class)
            ->canViewAny($user);
    }

    public function view(User $user, ClientMeeting $meeting): bool
    {
        return app(\App\Services\MeetingAgent\MeetingAuthorizationService::class)
            ->canView($user, $meeting);
    }

    public function create(User $user): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->isInternalStaff()) {
            return false;
        }

        return $user->hasPermission('meetings.create');
    }

    public function update(User $user, ClientMeeting $meeting): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->isInternalStaff()) {
            return false;
        }

        $isOwner = $meeting->internal_owner_id !== null && (int) $meeting->internal_owner_id === (int) $user->id;
        if ($meeting->isRestrictedPrivateClassification() && ! $isOwner) {
            return false;
        }

        if ($meeting->client_id !== null) {
            $clientId = (int) $meeting->client_id;
            $assignedClientIds = $user->getAssignedClientIds();
            $isAssigned = in_array('*', $assignedClientIds, true)
                || in_array($clientId, array_map('intval', $assignedClientIds), true);

            return ($isOwner || $isAssigned) && $user->hasPermission('meetings.update', $clientId);
        }

        // Unmapped internal meetings (client_id === null): only explicit internal owner with meetings.update
        // may edit; attendance or scanning never grants update rights.
        return $isOwner && $user->hasPermission('meetings.update');
    }

    public function delete(User $user, ClientMeeting $meeting): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->isInternalStaff()) {
            return false;
        }

        $isOwner = $meeting->internal_owner_id !== null && (int) $meeting->internal_owner_id === (int) $user->id;
        if ($meeting->isRestrictedPrivateClassification() && ! $isOwner) {
            return false;
        }

        if ($meeting->client_id !== null) {
            $clientId = (int) $meeting->client_id;
            $assignedClientIds = $user->getAssignedClientIds();
            $isClientAssigned = in_array('*', $assignedClientIds, true)
                || in_array($clientId, array_map('intval', $assignedClientIds), true);

            return $isClientAssigned && $user->hasPermission('meetings.delete', $clientId);
        }

        // Unmapped internal meetings (client_id === null): only explicit internal owner with meetings.delete
        // may delete; attendance or scanning never grants delete rights.
        return $isOwner && $user->hasPermission('meetings.delete');
    }
}
