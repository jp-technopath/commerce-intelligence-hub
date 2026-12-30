<?php

namespace App\Filament\Resources;

use App\Enums\MeetingSource;
use App\Enums\MeetingStatus;
use App\Filament\Resources\ClientMeetingResource\Pages;
use App\Models\Client;
use App\Models\ClientMeeting;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ClientMeetingResource extends Resource
{
    protected static ?string $model = ClientMeeting::class;

    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';

    protected static ?string $navigationGroup = 'Meetings';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Customer Meetings';

    protected static ?string $slug = 'client-meetings';

    protected static ?string $modelLabel = 'Customer Meeting';

    protected static ?string $pluralModelLabel = 'Customer Meetings';

    public static function canViewAny(): bool
    {
        return app(\App\Services\MeetingAgent\MeetingAuthorizationService::class)
            ->canViewAny(auth()->user());
    }

    public static function canCreate(): bool
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        if (! $user->isInternalStaff()) {
            return false;
        }

        return $user->hasPermission('meetings.create');
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Meeting Details')
                ->schema([
                    Forms\Components\TextInput::make('title')
                        ->required()
                        ->maxLength(255)
                        ->columnSpanFull(),

                    Forms\Components\Select::make('client_id')
                        ->relationship('client', 'name', function (Builder $query) {
                            /** @var \App\Models\User|null $user */
                            $user = Auth::user();
                            if (! $user || $user->isSuperAdmin()) {
                                return $query;
                            }

                            $assignedClientIds = array_map('intval', array_diff($user->getAssignedClientIds(), ['*']));

                            return $assignedClientIds === []
                                ? $query->whereRaw('1 = 0')
                                : $query->whereIn('id', $assignedClientIds);
                        })
                        ->searchable()
                        ->preload()
                        ->nullable()
                        ->live()
                        ->afterStateUpdated(function (Forms\Get $get, Forms\Set $set, ?string $state) {
                            if ($state) {
                                $client = Client::find($state);
                                if ($client && ! empty($client->jira_project_key)) {
                                    $set('project_key', $client->jira_project_key);
                                }
                            }
                        }),

                    Forms\Components\TextInput::make('project_key')
                        ->label('Jira Project Key')
                        ->nullable(),

                    Forms\Components\DateTimePicker::make('meeting_start_at')
                        ->required()
                        ->label('Start Time'),

                    Forms\Components\DateTimePicker::make('meeting_end_at')
                        ->label('End Time'),

                    Forms\Components\TextInput::make('timezone')
                        ->default('UTC'),

                    Forms\Components\Select::make('internal_owner_id')
                        ->relationship('owner', 'name')
                        ->searchable()
                        ->preload()
                        ->default(fn () => auth()->id())
                        ->label('Owner'),

                    Forms\Components\Select::make('status')
                        ->options(collect(MeetingStatus::cases())->mapWithKeys(
                            fn ($case) => [$case->value => $case->label()]
                        ))
                        ->default(MeetingStatus::Detected->value),

                    Forms\Components\Select::make('source')
                        ->options(collect(MeetingSource::cases())->mapWithKeys(
                            fn ($case) => [$case->value => $case->label()]
                        ))
                        ->default(MeetingSource::Manual->value),
                ])
                ->columns(2),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('title')
                    ->searchable()
                    ->weight(FontWeight::Bold)
                    ->limit(50)
                    ->wrap(),

                Tables\Columns\TextColumn::make('client.name')
                    ->label('Client')
                    ->badge()
                    ->color(fn ($state) => $state ? 'primary' : 'warning')
                    ->default('Unmapped')
                    ->searchable(),

                Tables\Columns\TextColumn::make('meeting_start_at')
                    ->label('Meeting Date')
                    ->dateTime('M j, Y g:i A')
                    ->sortable(),

                Tables\Columns\TextColumn::make('owner.name')
                    ->label('Owner')
                    ->visible(fn (): bool => auth()->user()?->isInternalStaff() ?? false)
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('source')
                    ->badge()
                    ->color(fn (MeetingSource $state) => $state->color())
                    ->formatStateUsing(fn (MeetingSource $state) => $state->label())
                    ->visible(fn (): bool => auth()->user()?->isInternalStaff() ?? false)
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (MeetingStatus $state) => $state->color())
                    ->formatStateUsing(fn (MeetingStatus $state) => $state->label()),

                Tables\Columns\IconColumn::make('has_prep')
                    ->label('Prep')
                    ->boolean()
                    ->visible(fn (): bool => auth()->user()?->isInternalStaff() ?? false)
                    ->getStateUsing(fn ($record) => $record->prep !== null),

                Tables\Columns\IconColumn::make('has_followup')
                    ->label('Follow-Up')
                    ->boolean()
                    ->visible(fn (): bool => auth()->user()?->isInternalStaff() ?? false)
                    ->getStateUsing(fn ($record) => $record->followUp !== null),

                Tables\Columns\IconColumn::make('has_gmail_draft')
                    ->label('Draft')
                    ->boolean()
                    ->visible(fn (): bool => auth()->user()?->isInternalStaff() ?? false)
                    ->getStateUsing(fn ($record) => ($record->prep?->gmail_draft_id || $record->followUp?->gmail_draft_id) !== null)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('view_scope')
                    ->label('View Scope')
                    ->visible(fn (): bool => auth()->user()?->isInternalStaff() ?? false)
                    ->options([
                        'my_meetings' => 'My Meetings (Creator / Owner)',
                        'all_team' => 'All Team Meetings',
                    ])
                    ->default('my_meetings')
                    ->query(function (Builder $query, array $data) {
                        $value = $data['value'] ?? 'my_meetings';
                        /** @var \App\Models\User|null $user */
                        $user = Auth::user();

                        if (! $user || ! $user->isInternalStaff()) {
                            return;
                        }

                        if ($value === 'my_meetings' || $value === 'my_invites') {
                            $query->ownedOrCreatedBy($user);
                        }
                    }),

                Tables\Filters\SelectFilter::make('status')
                    ->options(collect(MeetingStatus::cases())->mapWithKeys(
                        fn ($case) => [$case->value => $case->label()]
                    )),

                Tables\Filters\SelectFilter::make('client_id')
                    ->relationship('client', 'name', function ($query) {
                        /** @var User|null $user */
                        $user = Auth::user();
                        if (! $user) {
                            return $query;
                        }

                        if (! $user->isSuperAdmin()) {
                            $assignedClientIds = $user->getAssignedClientIds();
                            if (! in_array('*', $assignedClientIds)) {
                                $query->whereIn('id', $assignedClientIds);
                            }
                        }

                        return $query;
                    })
                    ->label('Client'),

                Tables\Filters\SelectFilter::make('internal_owner_id')
                    ->relationship('owner', 'name')
                    ->visible(fn (): bool => auth()->user()?->isInternalStaff() ?? false)
                    ->label('Owner'),

                Tables\Filters\SelectFilter::make('source')
                    ->visible(fn (): bool => auth()->user()?->isInternalStaff() ?? false)
                    ->options(collect(MeetingSource::cases())->mapWithKeys(
                        fn ($case) => [$case->value => $case->label()]
                    )),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make()
                    ->visible(fn (ClientMeeting $record) => auth()->user()?->can('update', $record) ?? false),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(fn () => (auth()->user()?->isInternalStaff() ?? false)
                            && ((auth()->user()?->isSuperAdmin() ?? false) || (auth()->user()?->hasPermission('meetings.delete') ?? false)))
                        ->action(function (Collection $records): void {
                            $user = auth()->user();
                            foreach ($records as $record) {
                                Gate::forUser($user)->authorize('delete', $record);
                                $record->delete();
                            }
                        }),
                ]),
            ])
            ->defaultSort('meeting_start_at', 'desc');
    }

    public static function getRelationManagers(): array
    {
        return [];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        /** @var \App\Models\User|null $user */
        $user = auth()->user();

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        return $query->visibleTo($user);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClientMeetings::route('/'),
            'create' => Pages\CreateClientMeeting::route('/create'),
            'view' => Pages\ViewClientMeeting::route('/{record}'),
            'edit' => Pages\EditClientMeeting::route('/{record}/edit'),
        ];
    }
}
