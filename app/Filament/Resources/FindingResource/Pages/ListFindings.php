<?php

namespace App\Filament\Resources\FindingResource\Pages;

use App\Enums\FindingPillar;
use App\Enums\FindingStatus;
use App\Filament\Resources\FindingResource;
use App\Filament\Widgets\BusinessInitiativesOverviewWidget;
use App\Jobs\Intelligence\GenerateAIAnalysis;
use App\Models\Client;
use App\Models\Finding;
use App\Services\Intelligence\CanonicalCustomerIdentityDisplayService;
use App\Services\Intelligence\ChangeDetectionEngine;
use App\Services\Intelligence\FindingDashboardCacheService;
use App\Services\Intelligence\FindingTypeRegistry;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Components\Tab;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Contracts\Pagination\Paginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

class ListFindings extends ListRecords
{
    protected static string $resource = FindingResource::class;

    #[Url]
    public ?int $selectedClientId = null;

    #[Url]
    public ?string $selectedPillar = null;

    /**
     * Request-scoped memoization for null-pillar ID classification so getTabs() and getTableQuery()
     * do not repeat Eloquent queries within the same Livewire request.
     *
     * @var array<string, array{by_pillar: array<string, array<int, int>>, unclassified: array<int, int>}>
     */
    protected array $memoizedNullPillarMaps = [];

    public function mount(): void
    {
        parent::mount();

        if (request()->has('selectedClientId')) {
            $this->selectedClientId = (int) request()->query('selectedClientId');
        } elseif (! empty($this->tableFilters['client_id']['value'])) {
            $this->selectedClientId = (int) $this->tableFilters['client_id']['value'];
        } else {
            $user = auth()->user();
            if ($user && ! $user->isSuperAdmin()) {
                $assigned = $user->getAssignedClientIds();
                if (! in_array('*', $assigned, true) && count($assigned) === 1) {
                    $this->selectedClientId = (int) $assigned[0];
                }
            }
        }

        if ($this->selectedClientId) {
            $this->tableFilters['client_id']['value'] = $this->selectedClientId;
        }

        if (request()->has('selectedPillar')) {
            $this->selectedPillar = request()->query('selectedPillar');
        }
    }

    protected function getHeaderWidgets(): array
    {
        return [
            BusinessInitiativesOverviewWidget::make([
                'selectedClientId' => $this->selectedClientId,
                'selectedPillar'   => $this->selectedPillar,
            ]),
        ];
    }

    public function getWidgetData(): array
    {
        return [
            'selectedClientId' => $this->selectedClientId,
            'selectedPillar'   => $this->selectedPillar,
        ];
    }

    public function getHeaderWidgetsColumns(): int | array
    {
        return 1;
    }

    public function getDefaultActiveTab(): string | int | null
    {
        return 'initiatives';
    }

    #[On('finding-client-filter-changed')]
    public function handleClientFilterChanged(?int $selectedClientId = null): void
    {
        if ($this->selectedClientId === $selectedClientId) {
            return;
        }

        $this->selectedClientId = $selectedClientId;
        $this->memoizedNullPillarMaps = [];

        if ($selectedClientId) {
            $this->tableFilters['client_id']['value'] = $selectedClientId;
        } else {
            unset($this->tableFilters['client_id']['value']);
        }

        $this->resetPage();
    }

    #[On('finding-pillar-filter-changed')]
    public function handlePillarFilterChanged(?string $selectedPillar = null): void
    {
        if ($this->selectedPillar === $selectedPillar) {
            return;
        }

        $this->selectedPillar = $selectedPillar;

        if ($this->selectedPillar === FindingPillar::TechnicalHealth->value) {
            $this->activeTab = 'technical_health';
        } elseif ($this->selectedPillar === FindingPillar::BusinessPerformance->value) {
            if ($this->activeTab === 'technical_health') {
                $this->activeTab = 'business_performance';
            }
        } elseif (in_array($this->selectedPillar, [FindingPillar::GrowthOpportunity->value, FindingPillar::BusinessRisk->value], true)) {
            if (in_array($this->activeTab, ['technical_health', 'business_performance'], true)) {
                $this->activeTab = 'initiatives';
            }
        }

        $this->resetPage();
    }

    /**
     * Retained for programmatic callers; attribute listener removed so widget filter changes
     * do not fire duplicate Livewire table re-renders.
     */
    public function handleFindingFilterChanged(?int $selectedClientId = null, ?string $selectedPillar = null): void
    {
        $this->handleClientFilterChanged($selectedClientId);
        $this->handlePillarFilterChanged($selectedPillar);
    }

    public function updatedTableFilters(): void
    {
        parent::updatedTableFilters();

        $tableClientId = $this->tableFilters['client_id']['value'] ?? null;
        $clientId = ! empty($tableClientId) ? (int) $tableClientId : null;

        if ($this->selectedClientId !== $clientId) {
            $this->selectedClientId = $clientId;
            $this->dispatch('finding-client-filter-changed', selectedClientId: $clientId);
        }
    }

    public function resetTableFiltersForm(): void
    {
        parent::resetTableFiltersForm();

        if ($this->selectedClientId !== null) {
            $this->selectedClientId = null;
            $this->dispatch('finding-client-filter-changed', selectedClientId: null);
        }
    }

    protected function getTableQuery(): ?Builder
    {
        $query = parent::getTableQuery();

        if ($this->selectedClientId) {
            $query->where('client_id', $this->selectedClientId);
        }

        if ($this->selectedPillar) {
            $matchingNullIds = $this->resolveNullPillarIdsForPillar($this->selectedPillar);
            $query->where(function (Builder $q) use ($matchingNullIds) {
                $q->where('finding_pillar', $this->selectedPillar);
                if (! empty($matchingNullIds)) {
                    $q->orWhereIn('id', $matchingNullIds);
                }
            });
        }

        return $query;
    }

    /**
     * Batch-preload identity displays once for the currently visible table page
     * so Title, Tooltip, and Description formatters incur zero per-row SQL queries.
     */
    public function getTableRecords(): EloquentCollection | Paginator | CursorPaginator
    {
        $records = parent::getTableRecords();
        $items = $records instanceof Paginator || $records instanceof CursorPaginator
            ? $records->getCollection()
            : $records;

        if ($items->isNotEmpty()) {
            \App\Support\CommerceCurrency::preloadForClients(
                $items->pluck('client_id')->filter()->unique()->all()
            );
            app(CanonicalCustomerIdentityDisplayService::class)
                ->preloadForFindings($items, auth()->user(), enforceAuth: true);
        }

        return $records;
    }

    /**
     * Classify findings whose stored `finding_pillar` is NULL once per client filter in a
     * lightweight column-only query (no eager-loaded Eloquent relations).
     *
     * @return array{by_pillar: array<string, array<int, int>>, unclassified: array<int, int>}
     */
    protected function resolveNullPillarClassificationMap(): array
    {
        $cacheKey = (string) ($this->selectedClientId ?? 'all');
        if (isset($this->memoizedNullPillarMaps[$cacheKey])) {
            return $this->memoizedNullPillarMaps[$cacheKey];
        }

        // Reuse getEloquentQuery authorization/client scope without eager-loading relations
        $nullRows = static::getResource()::getEloquentQuery()
            ->setEagerLoads([])
            ->when($this->selectedClientId, fn ($q) => $q->where('client_id', $this->selectedClientId))
            ->whereNull('finding_pillar')
            ->get(['id', 'client_id', 'finding_type', 'finding_category', 'source_type', 'source_id', 'status']);

        $byPillar = [];
        $unclassified = [];

        foreach ($nullRows as $row) {
            $classification = FindingTypeRegistry::classify($row);
            if (! empty($classification['requires_classification'])) {
                $unclassified[] = (int) $row->id;
            }
            $pillarVal = $classification['pillar_value'] ?? null;
            if ($pillarVal !== null) {
                $byPillar[$pillarVal][] = (int) $row->id;
            }
        }

        return $this->memoizedNullPillarMaps[$cacheKey] = [
            'by_pillar'    => $byPillar,
            'unclassified' => $unclassified,
        ];
    }

    protected function resolveNullPillarIdsForPillar(string $targetPillar): array
    {
        return $this->resolveNullPillarClassificationMap()['by_pillar'][$targetPillar] ?? [];
    }

    protected function resolveUnclassifiedNullPillarIds(): array
    {
        return $this->resolveNullPillarClassificationMap()['unclassified'];
    }

    public function getTabs(): array
    {
        $closedStatuses = [
            FindingStatus::Resolved->value,
            FindingStatus::Dismissed->value,
            FindingStatus::Ignored->value,
        ];

        $computeTabSummary = function () use ($closedStatuses): array {
            $nullMap = $this->resolveNullPillarClassificationMap();
            $techNullIds = $nullMap['by_pillar'][FindingPillar::TechnicalHealth->value] ?? [];
            $unclassifiedIds = $nullMap['unclassified'];

            $excludedFromInitiatives = array_values(array_unique(array_merge($techNullIds, $unclassifiedIds)));
            $excludedLookup = array_flip($excludedFromInitiatives);
            $techNullLookup = array_flip($techNullIds);
            $unclassifiedLookup = array_flip($unclassifiedIds);

            $initiativesOpen = 0;
            $businessPerformanceOpen = 0;
            $allCommercialOpen = 0;
            $techOpen = 0;
            $unclassifiedOpen = 0;
            $archivedCount = 0;

            $groupedCounts = static::getResource()::getEloquentQuery()
                ->setEagerLoads([])
                ->when($this->selectedClientId, fn ($q) => $q->where('client_id', $this->selectedClientId))
                ->whereNotNull('finding_pillar')
                ->selectRaw('finding_pillar, status, COUNT(*) as cnt')
                ->groupBy('finding_pillar', 'status')
                ->get();

            foreach ($groupedCounts as $row) {
                $status = (string) ($row->status instanceof FindingStatus ? $row->status->value : $row->status);
                $pillar = (string) ($row->finding_pillar instanceof FindingPillar ? $row->finding_pillar->value : $row->finding_pillar);
                $cnt = (int) $row->cnt;

                if (in_array($status, $closedStatuses, true)) {
                    $archivedCount += $cnt;
                    continue;
                }

                $allCommercialOpen += $cnt;
                if ($pillar === FindingPillar::TechnicalHealth->value) {
                    $techOpen += $cnt;
                } elseif ($pillar === FindingPillar::BusinessPerformance->value) {
                    $businessPerformanceOpen += $cnt;
                    $initiativesOpen += $cnt;
                } else {
                    $initiativesOpen += $cnt;
                }
            }

            if (! empty($techNullIds) || ! empty($unclassifiedIds) || ! empty($nullMap['by_pillar'])) {
                $nullStatuses = static::getResource()::getEloquentQuery()
                    ->setEagerLoads([])
                    ->when($this->selectedClientId, fn ($q) => $q->where('client_id', $this->selectedClientId))
                    ->whereNull('finding_pillar')
                    ->get(['id', 'status']);

                foreach ($nullStatuses as $row) {
                    $id = (int) $row->id;
                    $status = (string) ($row->status instanceof FindingStatus ? $row->status->value : $row->status);
                    if (in_array($status, $closedStatuses, true)) {
                        $archivedCount++;
                        continue;
                    }
                    $allCommercialOpen++;
                    if (isset($techNullLookup[$id])) {
                        $techOpen++;
                    }
                    if (isset($unclassifiedLookup[$id])) {
                        $unclassifiedOpen++;
                    }
                    if (! isset($excludedLookup[$id])) {
                        $initiativesOpen++;
                    }
                }
            }

            return [
                'initiatives_open'          => $initiativesOpen,
                'business_performance_open' => $businessPerformanceOpen,
                'all_commercial_open'       => $allCommercialOpen,
                'tech_open'                 => $techOpen,
                'unclassified_open'         => $unclassifiedOpen,
                'archived_count'            => $archivedCount,
                'excluded_from_initiatives' => $excludedFromInitiatives,
                'tech_null_ids'             => $techNullIds,
            ];
        };

        $actor = auth()->user();
        $tabSummary = $actor instanceof \App\Models\User
            ? app(FindingDashboardCacheService::class)->getListTabsSummary($this->selectedClientId, $actor, $computeTabSummary)
            : $computeTabSummary();

        $initiativesOpen = $tabSummary['initiatives_open'];
        $businessPerformanceOpen = $tabSummary['business_performance_open'] ?? 0;
        $allCommercialOpen = $tabSummary['all_commercial_open'];
        $techOpen = $tabSummary['tech_open'];
        $unclassifiedOpen = $tabSummary['unclassified_open'];
        $archivedCount = $tabSummary['archived_count'];
        $excludedFromInitiatives = $tabSummary['excluded_from_initiatives'];
        $techNullIds = $tabSummary['tech_null_ids'];

        $applyNonTechFilter = function (Builder $query) use ($excludedFromInitiatives): Builder {
            $query->where(function (Builder $q) {
                $q->whereNull('finding_pillar')
                    ->orWhere('finding_pillar', '!=', FindingPillar::TechnicalHealth->value);
            });
            if (! empty($excludedFromInitiatives)) {
                $query->whereNotIn('id', $excludedFromInitiatives);
            }
            return $query;
        };

        $applyTechFilter = function (Builder $query) use ($techNullIds): Builder {
            return $query->where(function (Builder $q) use ($techNullIds) {
                $q->where('finding_pillar', FindingPillar::TechnicalHealth->value);
                if (! empty($techNullIds)) {
                    $q->orWhereIn('id', $techNullIds);
                }
            });
        };

        $tabs = [
            'initiatives' => Tab::make('Strategic Initiatives')
                ->icon('heroicon-m-briefcase')
                ->badge($initiativesOpen)
                ->badgeColor('primary')
                ->modifyQueryUsing(fn (Builder $query) => $applyNonTechFilter($query)
                    ->whereNotIn('status', $closedStatuses)),

            'business_performance' => Tab::make('Business Performance')
                ->icon('heroicon-m-chart-bar-square')
                ->badge($businessPerformanceOpen)
                ->badgeColor('info')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->where('finding_pillar', FindingPillar::BusinessPerformance->value)
                    ->whereNotIn('status', $closedStatuses)),

            'all_commercial' => Tab::make('All Commercial & Operational')
                ->icon('heroicon-m-chart-bar')
                ->badge($allCommercialOpen)
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $query->whereNotIn('status', $closedStatuses)),

            'technical_health' => Tab::make('Technical & Data Health')
                ->icon('heroicon-m-wrench-screwdriver')
                ->badge($techOpen)
                ->badgeColor('gray')
                ->modifyQueryUsing(fn (Builder $query) => $applyTechFilter($query)
                    ->whereNotIn('status', $closedStatuses)),
        ];

        if ($unclassifiedOpen > 0) {
            $tabs['classification_review'] = Tab::make('Classification Review')
                ->icon('heroicon-m-exclamation-triangle')
                ->badge($unclassifiedOpen)
                ->badgeColor('warning')
                ->modifyQueryUsing(fn (Builder $query) => $query
                    ->whereIn('id', $unclassifiedIds)
                    ->whereNotIn('status', $closedStatuses));
        }

        $tabs['archived'] = Tab::make('Resolved / Dismissed')
            ->icon('heroicon-m-archive-box')
            ->badge($archivedCount)
            ->badgeColor('gray')
            ->modifyQueryUsing(fn (Builder $query) => $query->whereIn('status', $closedStatuses));

        return $tabs;
    }

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('run_analysis')
                ->label('Run Analysis')
                ->icon('heroicon-o-sparkles')
                ->color('primary')
                ->visible(fn () => ! auth()->user()?->isClientOnly())
                ->form([
                    Forms\Components\Select::make('client_id')
                        ->label('Client')
                        ->options(Client::where('status', 'active')->external()->pluck('name', 'id'))
                        ->required()
                        ->searchable()
                        ->helperText('Select a client to run change detection and AI analysis for.'),
                    Forms\Components\Toggle::make('include_ai')
                        ->label('Generate AI recommendations for new findings')
                        ->live()
                        ->default(true),
                    Forms\Components\Select::make('model')
                        ->label('AI Model')
                        ->options(function () {
                            $models = config('meeting_agent.ai.openrouter_models', []);
                            $options = [];
                            foreach ($models as $model) {
                                $cleanModel = ltrim($model, '~');
                                $label = $model;
                                if (str_starts_with($model, '~')) {
                                    $label = $cleanModel . ' (Recommended)';
                                }
                                $options[$model] = $label;
                            }
                            return $options;
                        })
                        ->default(function () {
                            $models = config('meeting_agent.ai.openrouter_models', []);
                            foreach ($models as $model) {
                                if (str_starts_with($model, '~')) {
                                    return $model;
                                }
                            }
                            return config('meeting_agent.ai.openrouter_model', 'openai/gpt-4o');
                        })
                        ->visible(fn (Forms\Get $get) => $get('include_ai') && config('meeting_agent.ai.provider') === 'openrouter')
                        ->required(fn (Forms\Get $get) => $get('include_ai') && config('meeting_agent.ai.provider') === 'openrouter'),
                ])
                ->modalHeading('Run Intelligence Analysis')
                ->modalDescription('Analyzes recent metric changes and generates findings with severity and recommendations.')
                ->modalSubmitActionLabel('Run Analysis')
                ->action(function (array $data): void {
                    $client = Client::findOrFail($data['client_id']);
                    $engine = new ChangeDetectionEngine();

                    $newFindings = $engine->run($client);

                    // Optionally dispatch AI analysis for findings in the background
                    $pendingFindings = $client->findings()
                        ->whereDoesntHave('recommendations')
                        ->where('detected_at', '>=', now()->subHours(1))
                        ->get();

                    $aiDispatched = false;
                    if ($data['include_ai'] && $pendingFindings->isNotEmpty()) {
                        $pendingFindings->each(fn ($finding) => GenerateAIAnalysis::dispatch($finding, $data['model'] ?? null));
                        $aiDispatched = true;
                    }

                    if ($newFindings > 0) {
                        Notification::make()
                            ->title("Analysis Complete")
                            ->body("{$newFindings} new finding(s) detected for {$client->name}." . ($aiDispatched ? ' AI analysis dispatched in the background.' : ''))
                            ->success()
                            ->send();
                    } elseif ($aiDispatched) {
                        Notification::make()
                            ->title("AI Analysis Queued")
                            ->body("Dispatched AI analysis in the background for {$pendingFindings->count()} finding(s) on {$client->name}.")
                            ->success()
                            ->send();
                    } else {
                        Notification::make()
                            ->title('No New Findings')
                            ->body("No significant metric changes detected for {$client->name}.")
                            ->info()
                            ->send();
                    }
                }),

            Actions\Action::make('refresh_all')
                ->label('Refresh All Clients')
                ->icon('heroicon-o-arrow-path')
                ->color('gray')
                ->visible(fn () => ! auth()->user()?->isClientOnly())
                ->modalHeading('Refresh Findings for All Clients')
                ->modalDescription('This will run change detection across all active clients to find signals and anomalies in the synced data. This may take a few minutes.')
                ->modalSubmitActionLabel('Refresh All')
                ->action(function (): void {
                    $clients = Client::where('status', 'active')->external()->get();
                    $engine  = new ChangeDetectionEngine();
                    $total   = 0;

                    foreach ($clients as $client) {
                        try {
                            $newFindings = $engine->run($client);
                            $total += $newFindings;
                        } catch (\Exception $e) {
                            // Continue with other clients
                        }
                    }

                    Notification::make()
                        ->title('Refresh Complete')
                        ->body("{$total} new signal finding(s) detected across {$clients->count()} clients.")
                        ->success()
                        ->send();
                }),
        ];
    }
}
