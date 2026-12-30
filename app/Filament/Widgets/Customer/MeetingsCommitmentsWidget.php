<?php

namespace App\Filament\Widgets\Customer;

use App\Models\ClientMeeting;
use App\Services\MeetingAgent\MeetingAuthorizationService;
use Filament\Forms\Components\Placeholder;
use Filament\Support\Enums\MaxWidth;
use Filament\Tables;
use Filament\Tables\Actions\Action;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

class MeetingsCommitmentsWidget extends BaseWidget
{
    protected static ?int $sort = 3;

    protected $listeners = ['client-changed' => '$refresh'];

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'Meetings & Commitments';

    public static function canView(): bool
    {
        $user = Auth::user();
        $authService = app(MeetingAuthorizationService::class);
        $clientId = $authService->resolveAuthorizedPortalClientId($user);

        if (! $user || $clientId === null) {
            return false;
        }

        if ($user->isInternalStaff()) {
            return $authService->canViewAny($user);
        }

        return $user->hasPermission('meetings.view', $clientId)
            && ClientMeeting::query()
                ->visibleTo($user)
                ->where('client_id', $clientId)
                ->exists();
    }

    public function table(Table $table): Table
    {
        $user = Auth::user();
        $authService = app(MeetingAuthorizationService::class);
        $clientId = $authService->resolveAuthorizedPortalClientId($user);
        $isInternalStaff = $user?->isInternalStaff() ?? false;

        if (! $user || $clientId === null) {
            return $table
                ->paginated(false)
                ->query(ClientMeeting::query()->whereRaw('1 = 0'))
                ->columns([]);
        }

        $baseQuery = fn () => ClientMeeting::query()
            ->visibleTo($user)
            ->where('client_id', $clientId);

        // 1. Get 1 upcoming meeting ID within authorized visibility scope
        $upcomingId = $baseQuery()
            ->where('meeting_start_at', '>=', now())
            ->orderBy('meeting_start_at', 'asc')
            ->value('id');

        // 2. Get last 2 past meeting IDs within authorized visibility scope
        $pastIds = $baseQuery()
            ->where('meeting_start_at', '<', now())
            ->orderBy('meeting_start_at', 'desc')
            ->limit(2)
            ->pluck('id')
            ->toArray();

        $targetIds = array_filter(array_merge([$upcomingId], $pastIds));

        // If no upcoming meeting exists for this client, fall back to last 3 visible meetings
        if (empty($targetIds)) {
            $targetIds = $baseQuery()
                ->orderBy('meeting_start_at', 'desc')
                ->limit(3)
                ->pluck('id')
                ->toArray();
        }

        return $table
            ->paginated(false)
            ->contentGrid([
                'md' => 3,
                'xl' => 3,
            ])
            ->query(
                $baseQuery()
                    ->whereIn('id', count($targetIds) > 0 ? $targetIds : [0])
                    ->orderBy('meeting_start_at', 'desc')
            )
            ->columns([
                Tables\Columns\Layout\Stack::make([
                    Tables\Columns\Layout\Split::make([
                        Tables\Columns\TextColumn::make('status')
                            ->badge()
                            ->formatStateUsing(function (ClientMeeting $record): string {
                                return $record->meeting_start_at >= now() ? 'UPCOMING SYNC' : 'PAST SYNC';
                            })
                            ->color(function (ClientMeeting $record): string {
                                return $record->meeting_start_at >= now() ? 'success' : 'gray';
                            }),

                        Tables\Columns\TextColumn::make('meeting_start_at')
                            ->dateTime('M d, H:i')
                            ->color('gray')
                            ->alignEnd(),
                    ]),

                    Tables\Columns\TextColumn::make('title')
                        ->weight('bold')
                        ->size(Tables\Columns\TextColumn\TextColumnSize::Large),

                    Tables\Columns\Layout\Split::make([
                        Tables\Columns\TextColumn::make('owner.name')
                            ->formatStateUsing(fn ($state) => $state ? "👤 Host: {$state}" : '👤 Unassigned')
                            ->color('gray')
                            ->size(Tables\Columns\TextColumn\TextColumnSize::Small),

                        Tables\Columns\TextColumn::make('action_items_count')
                            ->counts([
                                'actionItems as action_items_count' => fn ($q) => $isInternalStaff
                                    ? $q
                                    : $q->where('is_customer_facing', true),
                            ])
                            ->formatStateUsing(fn ($state) => "📌 {$state} Action Items")
                            ->color('primary')
                            ->alignEnd(),
                    ]),
                ])->space(3),
            ])
            ->actions([
                Action::make('join_meeting')
                    ->label('Join Meeting')
                    ->icon('heroicon-m-video-camera')
                    ->color('success')
                    ->button()
                    ->url(fn (ClientMeeting $record): ?string => $isInternalStaff
                        ? ($record->metadata['meet_link'] ?? $record->metadata['html_link'] ?? null)
                        : ($record->metadata['meet_link'] ?? null))
                    ->openUrlInNewTab()
                    ->visible(function (ClientMeeting $record) use ($user, $isInternalStaff): bool {
                        if (! $user->can('view', $record)) {
                            return false;
                        }

                        return $isInternalStaff
                            ? ! empty($record->metadata['meet_link'] ?? $record->metadata['html_link'] ?? null)
                            : ! empty($record->metadata['meet_link'] ?? null);
                    }),

                Action::make('view_meeting_details')
                    ->label('View Details')
                    ->icon('heroicon-m-information-circle')
                    ->visible(fn (ClientMeeting $record): bool => Auth::user()?->can('view', $record) ?? false)
                    ->authorize(fn (ClientMeeting $record): bool => Auth::user()?->can('view', $record) ?? false)
                    ->modalHeading(fn (ClientMeeting $record): string => $record->title)
                    ->modalDescription(function (ClientMeeting $record): string {
                        $start = $record->meeting_start_at ? $record->meeting_start_at->format('l, F j, Y \a\t g:i A T') : 'Scheduled Sync';
                        $host = $record->owner?->name ?? 'Technopath Team';

                        return "📅 {$start} • 👤 Host: {$host}";
                    })
                    ->modalWidth(MaxWidth::FourExtraLarge)
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->form(function (ClientMeeting $record): array {
                        Gate::authorize('view', $record);

                        $actor = Auth::user();
                        $isStaff = $actor?->isInternalStaff() ?? false;

                        $record->loadMissing([
                            'owner',
                            'prep',
                            'followUp',
                            'actionItems' => fn ($q) => $isStaff ? $q : $q->where('is_customer_facing', true),
                        ]);

                        return [
                            Placeholder::make('meeting_modal_content')
                                ->hiddenLabel()
                                ->content(fn () => view('filament.widgets.customer.meeting-details-modal', [
                                    'meeting' => $record,
                                ])),
                        ];
                    }),
            ]);
    }
}
