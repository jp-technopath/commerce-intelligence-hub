<?php

namespace App\Filament\Widgets\Manager;

use App\Models\ClientMeeting;
use App\Models\User;
use App\Services\Intelligence\MeetingIntelligenceService;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ManagerMeetingIntelligenceWidget extends Widget
{
    protected static string $view = 'filament.widgets.manager.manager-meeting-intelligence-widget';

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 4;

    public function getMeetingsData(): array
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();
        if (! $user || ! $user->can('viewAny', ClientMeeting::class)) {
            return [
                'meetings'         => collect(),
                'unassigned_count' => 0,
            ];
        }

        /** @var MeetingIntelligenceService $service */
        $service = app(MeetingIntelligenceService::class);

        $query = ClientMeeting::with(['client', 'internalOwner', 'prep', 'followUp'])
            ->visibleTo($user)
            ->whereHas('client', fn ($q) => $q->withJiraProjectKey())
            ->where('meeting_start_at', '>=', now()->subDays(1))
            ->where('meeting_start_at', '<=', now()->addDays(7))
            ->orderBy('meeting_start_at', 'asc');

        $meetings = $query->get()->map(function ($m) use ($service) {
            $m->computed_prep_stage = $service->getMeetingPrepStage($m);
            $m->computed_followup_stage = $service->getMeetingFollowUpStage($m);
            return $m;
        });

        $unassignedCount = $meetings->filter(fn ($m) => ! $m->internal_owner_id)->count();

        return [
            'meetings'         => $meetings,
            'unassigned_count' => $unassignedCount,
        ];
    }

    public function syncMeetingIntelligence(): void
    {
        $user = Auth::user();
        abort_unless($user !== null && $user->isInternalStaff() && ($user->isSuperAdmin() || $user->hasPermission('meetings.update')), 403);

        /** @var MeetingIntelligenceService $service */
        $service = app(MeetingIntelligenceService::class);
        $count = $service->syncMeetingFindings();

        Notification::make()
            ->title('Meeting Intelligence Synced')
            ->body("Meeting readiness evaluated across portfolio ({$count} action items verified).")
            ->success()
            ->send();
    }

    public function assignOwner(int $meetingId, int $userId): void
    {
        $meeting = ClientMeeting::findOrFail($meetingId);
        Gate::authorize('update', $meeting);

        $meeting->update(['internal_owner_id' => $userId]);

        Notification::make()
            ->title('Owner Assigned')
            ->body("Assigned meeting to internal owner.")
            ->success()
            ->send();
    }
}
