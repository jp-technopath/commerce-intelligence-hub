<?php

namespace App\Filament\Resources;

use App\Enums\FindingCategory;
use App\Enums\FindingPillar;
use App\Enums\FindingSeverity;
use App\Enums\FindingStatus;
use App\Enums\FindingValence;
use App\Filament\Resources\FindingResource\Pages;
use App\Filament\Resources\FindingResource\RelationManagers;
use App\Models\Client;
use App\Models\Finding;
use App\Models\User;
use App\Services\Intelligence\AIAnalyst;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class FindingResource extends Resource
{
    protected static ?string $model = Finding::class;

    protected static ?string $navigationIcon  = 'heroicon-o-magnifying-glass-circle';
    protected static ?string $navigationLabel = 'Findings';
    protected static ?string $navigationGroup = 'Intelligence';
    protected static ?int    $navigationSort  = 1;

    public static function canViewAny(): bool
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return $user->hasPermission('findings.view_any') || $user->hasPermission('findings.view');
    }

    public static function shouldRegisterNavigation(): bool
    {
        return static::canViewAny();
    }

    public static function getNavigationBadge(): ?string
    {
        if (! static::canViewAny()) {
            return null;
        }

        $count = static::getEloquentQuery()
            ->whereIn('status', [
                FindingStatus::New->value,
                FindingStatus::Investigating->value,
            ])
            ->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Form (for editing status / notes inline)
    // ─────────────────────────────────────────────────────────────────────────

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('status')
                ->options(collect(FindingStatus::cases())->mapWithKeys(
                    fn ($s) => [$s->value => $s->label()]
                ))
                ->required(),

            Forms\Components\Select::make('severity')
                ->options(collect(FindingSeverity::cases())->mapWithKeys(
                    fn ($s) => [$s->value => $s->label()]
                ))
                ->required(),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Table
    // ─────────────────────────────────────────────────────────────────────────

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('detected_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('severity')
                    ->badge()
                    ->color(fn (FindingSeverity $state, Finding $record) => $record->finding_valence === FindingValence::Positive
                        ? 'success'
                        : ($record->finding_valence === FindingValence::Informational ? 'info' : $state->color()))
                    ->formatStateUsing(fn (FindingSeverity $state, Finding $record) => $record->finding_valence === FindingValence::Positive
                        ? ('Positive · ' . $state->label())
                        : $state->label())
                    ->sortable()
                    ->grow(false),

                Tables\Columns\TextColumn::make('client.name')
                    ->label('Client')
                    ->searchable()
                    ->sortable()
                    ->limit(20)
                    ->tooltip(fn (Finding $record) => $record->client?->name)
                    ->grow(false),

                Tables\Columns\TextColumn::make('title')
                    ->label('Finding')
                    ->formatStateUsing(fn (Finding $record): string => app(\App\Services\Intelligence\CanonicalCustomerIdentityDisplayService::class)->formatFindingTitle($record))
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        $like = '%' . $search . '%';
                        $user = auth()->user();

                        $factsQuery = \App\Models\CommerceCustomerPurchaseFact::query()
                            ->where(function ($w) use ($like) {
                                $w->where('company_name', 'like', $like)
                                    ->orWhere('customer_name', 'like', $like)
                                    ->orWhere('customer_email', 'like', $like)
                                    ->orWhere('customer_id', 'like', $like);
                            });

                        if ($user && ! $user->isSuperAdmin()) {
                            $assigned = $user->getAssignedClientIds();
                            if (! in_array('*', $assigned, true)) {
                                $factsQuery->whereIn('client_id', $assigned);
                            }
                        }

                        $matchedFacts = $factsQuery->get(['client_id', 'customer_identity_hash', 'canonical_account_id']);

                        $hashesByClient = [];
                        $canonicalsByClient = [];
                        foreach ($matchedFacts as $fact) {
                            $cid = (int) $fact->client_id;
                            if (! empty($fact->customer_identity_hash)) {
                                $hashesByClient[$cid][(string) $fact->customer_identity_hash] = true;
                            }
                            if (! empty($fact->canonical_account_id)) {
                                $canonicalsByClient[$cid][(string) $fact->canonical_account_id] = true;
                            }
                        }

                        foreach ($canonicalsByClient as $cid => $canonMap) {
                            $aliasHashes = \App\Models\CommerceCustomerIdentityMapping::where('client_id', $cid)
                                ->where('identity_type', 'source_identity_hash')
                                ->where('is_active', true)
                                ->whereIn('canonical_account_id', array_keys($canonMap))
                                ->pluck('identity_value');

                            foreach ($aliasHashes as $ah) {
                                if (! empty($ah)) {
                                    $hashesByClient[$cid][(string) $ah] = true;
                                }
                            }
                        }

                        return $query->where(function (Builder $q) use ($like, $hashesByClient) {
                            $q->where('findings.title', 'like', $like);
                            foreach ($hashesByClient as $cid => $hashSet) {
                                $hashes = array_keys($hashSet);
                                if (! empty($hashes)) {
                                    $q->orWhere(function (Builder $cq) use ($cid, $hashes) {
                                        $cq->where('findings.client_id', $cid)
                                            ->whereIn('findings.account_identity_hash', $hashes);
                                    });
                                }
                            }
                        });
                    })
                    ->limit(60)
                    ->tooltip(fn (Finding $record) => app(\App\Services\Intelligence\CanonicalCustomerIdentityDisplayService::class)->formatFindingTitle($record))
                    ->description(function (Finding $record): ?string {
                        if (! empty($record->account_identity_hash)) {
                            $display = app(\App\Services\Intelligence\CanonicalCustomerIdentityDisplayService::class)
                                ->resolveForFinding($record);
                            $parts = [$display['account_label']];
                            if (! empty($display['customer_id'])) {
                                $parts[] = "CID #{$display['customer_id']}";
                            } elseif (! empty($display['is_guest_account'])) {
                                $parts[] = 'Guest';
                            }
                            if (! empty($display['latest_order_increment_id'])) {
                                $parts[] = "Order #{$display['latest_order_increment_id']}";
                            }
                            return implode(' · ', $parts);
                        }
                        return null;
                    })
                    ->wrap(),

                Tables\Columns\TextColumn::make('finding_category')
                    ->label('Category')
                    ->badge()
                    ->color(fn (FindingCategory $state) => $state->color())
                    ->formatStateUsing(fn (FindingCategory $state) => $state->label())
                    ->grow(false),

                Tables\Columns\TextColumn::make('estimated_revenue_impact')
                    ->label('Impact')
                    ->formatStateUsing(fn ($state, Finding $record) => $state !== null
                        ? \App\Support\CommerceCurrency::format((float) $state, \App\Support\CommerceCurrency::resolveForClient($record->client_id, is_array($record->evidence_json) ? $record->evidence_json : null))
                        : '—')
                    ->description(fn (Finding $record): ?string => $record->impact_nature instanceof \App\Enums\ImpactNature
                        ? $record->impact_nature->label()
                        : ($record->impact_nature ? \Illuminate\Support\Str::headline($record->impact_nature) : null))
                    ->sortable()
                    ->grow(false),

                Tables\Columns\TextColumn::make('responsibleUser.name')
                    ->label('Assigned')
                    ->placeholder('Unassigned')
                    ->sortable()
                    ->grow(false),

                Tables\Columns\TextColumn::make('status')
                    ->badge()
                    ->color(fn (FindingStatus $state) => $state->color())
                    ->formatStateUsing(fn (FindingStatus $state) => $state->label())
                    ->description(function (Finding $record): ?string {
                        if ($record->isActionCompleted()) {
                            if ($record->isOutcomeMeasured()) {
                                if ($record->hasObservedPostActionOrders()) {
                                    $currency = \App\Support\CommerceCurrency::resolveForClient($record->client_id);
                                    $observed = \App\Support\CommerceCurrency::format($record->getObservedPostActionRevenue(), $currency, 0);
                                    if ($record->hasModeledIncrementalLift()) {
                                        $lift = \App\Support\CommerceCurrency::format($record->getModeledIncrementalLift(), $currency, 0);
                                        return "Observed: {$observed} (Modeled Lift: {$lift})";
                                    }
                                    return "Observed: {$observed} (Within Baseline)";
                                }
                                return 'Outcome Measured (0 Orders)';
                            }
                            return 'Action Done (Awaiting Results)';
                        }
                        return null;
                    })
                    ->sortable()
                    ->grow(false),

                Tables\Columns\TextColumn::make('confidence_score')
                    ->label('Conf.')
                    ->formatStateUsing(fn ($state) => $state ? round($state * 100) . '%' : '—')
                    ->sortable()
                    ->grow(false)
                    ->alignCenter(),

                Tables\Columns\TextColumn::make('detected_at')
                    ->label('Detected')
                    ->date('M j')
                    ->sortable()
                    ->grow(false),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('client_id')
                    ->label('Client')
                    ->options(function () {
                        /** @var User|null $user */
                        $user = \Illuminate\Support\Facades\Auth::user();
                        if (! $user) return [];

                        $query = Client::external();
                        if (! $user->isSuperAdmin()) {
                            $assignedClientIds = $user->getAssignedClientIds();
                            if (! in_array('*', $assignedClientIds)) {
                                $query->whereIn('id', $assignedClientIds);
                            }
                        }
                        return $query->pluck('name', 'id')->toArray();
                    })
                    ->searchable(),

                Tables\Filters\SelectFilter::make('severity')
                    ->options(collect(FindingSeverity::cases())->mapWithKeys(
                        fn ($s) => [$s->value => $s->label()]
                    ))
                    ->multiple(),

                Tables\Filters\SelectFilter::make('finding_pillar')
                    ->label('Pillar')
                    ->options(collect(FindingPillar::cases())->mapWithKeys(
                        fn ($p) => [$p->value => $p->label()]
                    ))
                    ->multiple(),

                Tables\Filters\SelectFilter::make('finding_category')
                    ->label('Category')
                    ->options(collect(FindingCategory::cases())->mapWithKeys(
                        fn ($c) => [$c->value => $c->label()]
                    ))
                    ->multiple(),

                Tables\Filters\SelectFilter::make('status')
                    ->options(collect(FindingStatus::cases())->mapWithKeys(
                        fn ($s) => [$s->value => $s->label()]
                    ))
                    ->multiple(),

                Tables\Filters\SelectFilter::make('visibility_classification')
                    ->label('Visibility')
                    ->options([
                        'customer_visible' => 'Customer Visible',
                        'internal'         => 'Internal Only',
                    ])
                    ->visible(fn () => ! auth()->user()?->isClientOnly()),
            ])
            ->actions([
                Tables\Actions\Action::make('mark_under_review')
                    ->label('Review')
                    ->icon('heroicon-o-eye')
                    ->color('warning')
                    ->visible(fn (Finding $r) => ! auth()->user()?->isClientOnly() && $r->status === FindingStatus::New)
                    ->action(function (Finding $r) {
                        $r->transitionTo(FindingStatus::UnderReview, auth()->user(), 'Marked under review in table');
                    })
                    ->successNotificationTitle('Marked as under review'),

                Tables\Actions\Action::make('mark_approved')
                    ->label('Approve')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (Finding $r) => ! auth()->user()?->isClientOnly() && in_array($r->status, [FindingStatus::New, FindingStatus::UnderReview, FindingStatus::Investigating]))
                    ->action(function (Finding $r) {
                        $r->transitionTo(FindingStatus::Approved, auth()->user(), 'Approved in table');
                    })
                    ->successNotificationTitle('Approved finding'),

                Tables\Actions\Action::make('assign_user')
                    ->label('Assign')
                    ->icon('heroicon-o-user-plus')
                    ->color('primary')
                    ->visible(fn () => ! auth()->user()?->isClientOnly())
                    ->form([
                        Forms\Components\Select::make('responsible_user_id')
                            ->label('Forge Team Member')
                            ->options(fn (Finding $r) => User::getAuthorizedUsersForClient($r->client_id)->pluck('name', 'id'))
                            ->default(fn (Finding $r) => $r->responsible_user_id ?? auth()->id())
                            ->required()
                            ->searchable(),
                        Forms\Components\Textarea::make('notes')
                            ->label('Assignment Instructions / Notes')
                            ->placeholder('Optional instructions for the assignee...'),
                    ])
                    ->action(function (Finding $r, array $data) {
                        $assignee = User::find($data['responsible_user_id']);
                        $r->transitionTo(FindingStatus::Assigned, auth()->user(), $data['notes'] ?? null, $assignee);
                    })
                    ->successNotificationTitle('Finding assigned'),

                Tables\Actions\Action::make('mark_resolved')
                    ->label('Complete Action')
                    ->modalHeading('Complete Commercial Action')
                    ->modalDescription('Record representative outreach or technical action taken. Note: Marking an action complete documents operational execution and transfers the finding to outcome observation — it does NOT assume or claim recovered revenue.')
                    ->modalSubmitActionLabel('Mark Action Completed')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (Finding $r) => ! auth()->user()?->isClientOnly() && ! in_array($r->status, [FindingStatus::Resolved, FindingStatus::Dismissed]))
                    ->form([
                        Forms\Components\Select::make('business_outcome')
                            ->label('Action Type / Category')
                            ->options([
                                'reorder_secured'       => 'Reorder Secured',
                                'meeting_held'          => 'Client Meeting Held',
                                'quote_submitted'       => 'Quote / Proposal Submitted',
                                'cadence_normalized'    => 'Account Cadence Normalized',
                                'technical_fix_deployed'=> 'Technical Fix Deployed',
                                'no_action_needed'      => 'Reviewed - No Immediate Action',
                            ])
                            ->default('reorder_secured')
                            ->required(),
                        Forms\Components\Textarea::make('resolution_notes')
                            ->label('Action Taken & Resolution Notes')
                            ->required()
                            ->minLength(10)
                            ->placeholder('Record what action was taken (min 10 characters)...'),
                    ])
                    ->action(function (Finding $r, array $data) {
                        $r->transitionTo(FindingStatus::Resolved, auth()->user(), $data['resolution_notes'], null, $data['business_outcome'] ?? null);
                    })
                    ->successNotificationTitle('Action marked completed; observing revenue outcome'),

                Tables\Actions\Action::make('mark_dismissed')
                    ->label('Dismiss')
                    ->icon('heroicon-o-x-circle')
                    ->color('gray')
                    ->visible(fn (Finding $r) => ! auth()->user()?->isClientOnly() && ! in_array($r->status, [FindingStatus::Resolved, FindingStatus::Dismissed]))
                    ->form([
                        Forms\Components\Textarea::make('dismissal_reason')
                            ->label('Dismissal Reason')
                            ->required()
                            ->placeholder('Specify why this finding is being dismissed...'),
                    ])
                    ->action(function (Finding $r, array $data) {
                        $r->transitionTo(FindingStatus::Dismissed, auth()->user(), $data['dismissal_reason']);
                    })
                    ->successNotificationTitle('Finding dismissed'),

                Tables\Actions\Action::make('audit_trail')
                    ->label('Audit Trail')
                    ->icon('heroicon-o-clock')
                    ->color('gray')
                    ->modalHeading(fn (Finding $r) => "Audit History: {$r->title}")
                    ->modalContent(fn (Finding $r) => view('filament.components.finding-audit-trail', ['finding' => $r]))
                    ->modalSubmitAction(false),

                Tables\Actions\Action::make('generate_ai')
                    ->label('AI Analysis')
                    ->icon('heroicon-o-sparkles')
                    ->color('primary')
                    ->visible(fn (Finding $r) => ! auth()->user()?->isClientOnly() && ($r->relationLoaded('recommendations') ? $r->recommendations->isEmpty() : ! $r->recommendations()->exists()))
                    ->action(function (Finding $r): void {
                        $result = (new AIAnalyst())->analyse($r);
                        if ($result) {
                            Notification::make()->title('AI analysis generated')->success()->send();
                        } else {
                            Notification::make()
                                ->title('AI analysis failed')
                                ->body('Check that GEMINI_API_KEY is configured in .env')
                                ->warning()
                                ->send();
                        }
                    }),

                Tables\Actions\ViewAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\BulkAction::make('bulk_resolve')
                        ->label('Mark Resolved')
                        ->icon('heroicon-o-check-circle')
                        ->color('success')
                        ->visible(fn () => ! auth()->user()?->isClientOnly())
                        ->action(function ($records): void {
                            $records->each(fn ($r) => $r->update(['status' => FindingStatus::Resolved->value]));
                            app(\App\Services\Intelligence\FindingDashboardCacheService::class)->invalidateForClients($records->pluck('client_id')->all());
                        }),
                    Tables\Actions\BulkAction::make('bulk_ignore')
                        ->label('Ignore')
                        ->icon('heroicon-o-x-circle')
                        ->color('gray')
                        ->requiresConfirmation()
                        ->visible(fn () => ! auth()->user()?->isClientOnly())
                        ->action(function ($records): void {
                            $records->each(fn ($r) => $r->update(['status' => FindingStatus::Ignored->value]));
                            app(\App\Services\Intelligence\FindingDashboardCacheService::class)->invalidateForClients($records->pluck('client_id')->all());
                        }),
                ]),
            ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Infolist (view page)
    // ─────────────────────────────────────────────────────────────────────────

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\ViewEntry::make('ai_polling_indicator')
                ->view('filament.resources.finding-resource.entries.polling-indicator')
                ->columnSpanFull(),

            Infolists\Components\Section::make('Finding Details')
                ->columns(3)
                ->schema([
                    Infolists\Components\TextEntry::make('client.name')
                        ->label('Client'),

                    Infolists\Components\TextEntry::make('severity')
                        ->badge()
                        ->color(fn (FindingSeverity $state) => $state->color())
                        ->formatStateUsing(fn (FindingSeverity $state) => $state->label()),

                    Infolists\Components\TextEntry::make('status')
                        ->badge()
                        ->color(fn (FindingStatus $state) => $state->color())
                        ->formatStateUsing(fn (FindingStatus $state) => $state->label()),

                    Infolists\Components\TextEntry::make('finding_category')
                        ->label('Category')
                        ->badge()
                        ->color(fn (FindingCategory $state) => $state->color())
                        ->formatStateUsing(fn (FindingCategory $state) => $state->label()),

                    Infolists\Components\TextEntry::make('confidence_score')
                        ->label('Confidence')
                        ->formatStateUsing(fn ($state) => $state ? round($state * 100) . '%' : '—'),

                    Infolists\Components\TextEntry::make('estimated_revenue_impact')
                        ->label('Est. Revenue Impact')
                        ->formatStateUsing(fn ($state, Finding $record) => $state
                            ? \App\Support\CommerceCurrency::format((float) $state, \App\Support\CommerceCurrency::resolveForClient($record->client_id))
                            : '—'),

                    Infolists\Components\TextEntry::make('detected_at')
                        ->label('Detected')
                        ->dateTime('M j, Y g:i A'),

                    Infolists\Components\TextEntry::make('finding_type')
                        ->label('Type')
                        ->fontFamily('mono'),

                    Infolists\Components\TextEntry::make('customer_account_display')
                        ->label('Customer Account')
                        ->visible(fn (Finding $record): bool => ! empty($record->account_identity_hash) || ! empty($record->evidence_json['canonical_account_id']))
                        ->state(function (Finding $record): string {
                            $display = app(\App\Services\Intelligence\CanonicalCustomerIdentityDisplayService::class)
                                ->resolveForFinding($record);
                            return $display['account_label'];
                        })
                        ->helperText(function (Finding $record): ?string {
                            $display = app(\App\Services\Intelligence\CanonicalCustomerIdentityDisplayService::class)
                                ->resolveForFinding($record);
                            $parts = [];
                            if (! empty($display['secondary_badge'])) {
                                $parts[] = "Reference: {$display['secondary_badge']}";
                            }
                            if (! empty($display['latest_order_increment_id'])) {
                                $parts[] = "Latest Order #{$display['latest_order_increment_id']}";
                            }
                            return ! empty($parts) ? implode(' · ', $parts) : null;
                        }),
                ]),

            Infolists\Components\Section::make('Customer Identification & Source Traceability')
                ->visible(fn (Finding $record): bool => ! empty($record->account_identity_hash) || ! empty($record->evidence_json['canonical_account_id']))
                ->schema([
                    Infolists\Components\ViewEntry::make('customer_identity_traceability')
                        ->hiddenLabel()
                        ->view('filament.resources.finding-resource.entries.customer-identity-traceability')
                        ->columnSpanFull(),
                ]),

            Infolists\Components\Section::make('Description')
                ->schema([
                    Infolists\Components\TextEntry::make('description')
                        ->hiddenLabel()
                        ->formatStateUsing(fn (Finding $record): string => app(\App\Services\Intelligence\CanonicalCustomerIdentityDisplayService::class)->formatFindingDescription($record))
                        ->markdown(),
                ]),

            Infolists\Components\Section::make('AI Investigation Report')
                ->icon('heroicon-o-sparkles')
                ->iconColor('warning')
                ->visible(fn (Finding $record) => $record->relationLoaded('recommendations') ? $record->recommendations->isNotEmpty() : $record->recommendations()->exists())
                ->schema([
                    Infolists\Components\RepeatableEntry::make('recommendations')
                        ->hiddenLabel()
                        ->schema([
                            Infolists\Components\ViewEntry::make('formatted_report')
                                ->hiddenLabel()
                                ->view('filament.infolists.investigation-report')
                                ->columnSpanFull(),

                            Infolists\Components\TextEntry::make('model_used')
                                ->label('Model')
                                ->fontFamily('mono')
                                ->badge()
                                ->color('gray'),
                        ]),
                ]),

            Infolists\Components\Section::make('Supporting Data')
                ->collapsed()
                ->schema([
                    Infolists\Components\TextEntry::make('metadata_display')
                        ->hiddenLabel()
                        ->fontFamily('mono')
                        ->getStateUsing(
                            fn (Finding $record): string =>
                                json_encode($record->metadata_json ?? [], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
                        )
                        ->extraAttributes(['style' => 'white-space: pre-wrap; font-size: 0.78rem;']),
                ]),
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Pages
    // ─────────────────────────────────────────────────────────────────────────

    public static function getRelations(): array
    {
        return [
            RelationManagers\RecommendationsRelationManager::class,
            RelationManagers\InvestigationNotesRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListFindings::route('/'),
            'view'  => Pages\ViewFinding::route('/{record}'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['client', 'responsibleUser', 'recommendations.outcome', 'outcomes']);

        // Findings resource tracks external client intelligence; exclude internal agency entities
        $query->whereHas('client', fn ($q) => $q->external());

        /** @var User|null $currentUser */
        $currentUser = \Illuminate\Support\Facades\Auth::user();

        if (! $currentUser || $currentUser->isSuperAdmin()) {
            return $query;
        }

        $assignedClientIds = $currentUser->getAssignedClientIds();
        if (! in_array('*', $assignedClientIds, true)) {
            $query->whereIn('client_id', $assignedClientIds);
        }

        // Filter by visibility classification if customer role
        if ($currentUser->hasRole([\App\Models\Role::ROLE_CUSTOMER_ADMIN, \App\Models\Role::ROLE_CLIENT_USER])
            && ! $currentUser->hasRole([\App\Models\Role::ROLE_PRODUCT_OWNER, \App\Models\Role::ROLE_ANALYST, \App\Models\Role::ROLE_ENGINEER])) {
            $query->customerVisible()
                ->whereNotIn('visibility_classification', [
                    \App\Services\VisibilityService::CLASSIFICATION_RESTRICTED_TECHNICAL,
                    \App\Services\VisibilityService::CLASSIFICATION_RESTRICTED_FINANCIAL,
                ]);
        }

        return $query;
    }
}
