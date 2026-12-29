<?php

namespace App\Filament\Resources\ClientMeetingResource\Pages;

use App\Filament\Resources\ClientMeetingResource;
use App\Filament\Resources\ClientMeetingResource\Actions\GenerateFollowUpAction;
use App\Filament\Resources\ClientMeetingResource\Actions\GeneratePrepAction;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;

class EditClientMeeting extends EditRecord
{
    protected static string $resource = ClientMeetingResource::class;

    protected function getHeaderActions(): array
    {
        return [
            GeneratePrepAction::make(),
            GenerateFollowUpAction::make(),
            Actions\ViewAction::make(),
            Actions\DeleteAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $user = auth()->user();
        $record = $this->getRecord();
        abort_unless($user !== null && $user->can('update', $record), 403);

        if (! $user->isSuperAdmin() && ! empty($data['client_id'])) {
            $clientId = (int) $data['client_id'];
            $assigned = array_map('intval', array_diff($user->getAssignedClientIds(), ['*']));
            abort_unless(in_array($clientId, $assigned, true) && $user->hasPermission('meetings.update', $clientId), 403);
        }

        return $data;
    }
}
