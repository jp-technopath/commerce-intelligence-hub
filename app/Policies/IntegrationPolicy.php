<?php

namespace App\Policies;

use App\Models\Integration;
use App\Models\User;

class IntegrationPolicy
{
    public function viewAny(User $user): bool
    {
        if (! $user->isInternalStaff()) {
            return false;
        }

        return $user->isSuperAdmin()
            || $user->hasPermission('integrations.view_any')
            || $user->hasPermission('integrations.view');
    }

    public function view(User $user, Integration $integration): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->isInternalStaff()) {
            return false;
        }

        $assignedClientIds = $user->getAssignedClientIds();
        $isAssigned = in_array('*', $assignedClientIds) || in_array($integration->client_id, $assignedClientIds);

        return $isAssigned && ($user->hasPermission('integrations.view', $integration->client_id) || $user->hasPermission('integrations.view_any', $integration->client_id));
    }

    public function create(User $user): bool
    {
        if (! $user->isInternalStaff()) {
            return false;
        }

        return $user->hasPermission('integrations.create');
    }

    public function update(User $user, Integration $integration): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->isInternalStaff()) {
            return false;
        }

        $assignedClientIds = $user->getAssignedClientIds();
        $isAssigned = in_array('*', $assignedClientIds) || in_array($integration->client_id, $assignedClientIds);

        return $isAssigned && $user->hasPermission('integrations.update', $integration->client_id);
    }

    public function delete(User $user, Integration $integration): bool
    {
        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->isInternalStaff()) {
            return false;
        }

        $assignedClientIds = $user->getAssignedClientIds();
        $isAssigned = in_array('*', $assignedClientIds) || in_array($integration->client_id, $assignedClientIds);

        return $isAssigned && $user->hasPermission('integrations.delete', $integration->client_id);
    }
}
