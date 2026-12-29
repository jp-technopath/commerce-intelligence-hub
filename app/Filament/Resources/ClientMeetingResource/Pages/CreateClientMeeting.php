<?php

namespace App\Filament\Resources\ClientMeetingResource\Pages;

use App\Filament\Resources\ClientMeetingResource;
use Filament\Resources\Pages\CreateRecord;

class CreateClientMeeting extends CreateRecord
{
    protected static string $resource = ClientMeetingResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = auth()->user();
        abort_unless($user !== null && $user->can('create', \App\Models\ClientMeeting::class), 403);

        if (! $user->isSuperAdmin()) {
            if (! empty($data['client_id'])) {
                $clientId = (int) $data['client_id'];
                $assigned = array_map('intval', array_diff($user->getAssignedClientIds(), ['*']));
                abort_unless(in_array($clientId, $assigned, true) && $user->hasPermission('meetings.create', $clientId), 403);
            }

            if (empty($data['internal_owner_id'])) {
                $data['internal_owner_id'] = $user->id;
            }
        }

        return $data;
    }
}
