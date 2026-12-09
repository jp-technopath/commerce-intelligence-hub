<?php

namespace App\Filament\Widgets;

use App\Enums\FindingExecutionStatus;
use App\Enums\FindingPillar;
use App\Enums\FindingStatus;
use App\Enums\TargetBusinessRole;
use App\Models\Client;
use App\Models\Finding;
use App\Models\PmProject;
use App\Models\PmWorkItem;
use App\Models\User;
use App\Services\Intelligence\CanonicalCustomerIdentityDisplayService;
use App\Services\Intelligence\CustomerPurchaseAnalysisService;
use App\Services\Intelligence\FindingDashboardCacheService;
use App\Services\Intelligence\InitiativeAggregationService;
use App\Services\PM\FindingPmSyncService;
use App\Services\PM\ProjectManagementProvider;
use Filament\Notifications\Notification;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Livewire\Attributes\On;
use Livewire\Attributes\Url;

class BusinessInitiativesOverviewWidget extends Widget
{
    protected static string $view = 'filament.widgets.business-initiatives-overview-widget';

    protected static bool $isLazy = false;

    protected static ?int $sort = 1;

    protected int|string|array $columnSpan = 'full';

    #[Url]
    public ?int $selectedClientId = null;

    #[Url]
    public ?string $selectedPillar = null;

    #[Url]
    public ?string $selectedInitiativeId = null;

    public int $drillDownPage = 1;

    /**
     * @var array<int, int>
     */
    public array $expandedFindingIds = [];

    // Modal state for assigning finding
    #[Url]
    public ?int $assignFindingId = null;
    public ?int $assigneeUserId = null;
    public ?string $assignTargetRole = 'sales';
    public ?string $assignNotes = null;

    // Modal state for creating PM work item
    #[Url]
    public ?int $createPmFindingId = null;
    public ?int $createPmProjectId = null;
    public ?string $createPmTitle = null;
    public ?string $createPmDescription = null;
    public ?string $createPmPriority = 'Medium';
    public ?string $createPmIssueType = 'Task';

    // Modal state for linking PM work item
    #[Url]
    public ?int $linkPmFindingId = null;
    public ?int $linkPmWorkItemId = null;

    // Modal state for resolving finding
    #[Url]
    public ?int $resolveFindingId = null;
    public ?string $resolutionNotes = null;
    public ?string $businessOutcome = 'reorder_secured';

    // Modal state for dismissing finding
    public ?int $dismissFindingId = null;
    public ?string $dismissalReason = null;

    // Batch approval confirmation modal state
    #[Url]
    public ?string $batchApproveInitiativeId = null;
    public array $batchApproveSummary = [];

    // Audit trail view
    #[Url]
    public ?int $auditFindingId = null;

    /**
     * Request-lifecycle-only memoized data (never serialized in Livewire snapshots, never stores PII publicly).
     */
    protected ?array $activeFindingCustomerDisplay = null;
    protected ?Collection $memoizedInitiatives = null;
    protected ?string $memoizedInitiativesKey = null;
    protected ?array $memoizedSelectedInitiative = null;
    protected ?string $memoizedSelectedInitiativeKey = null;
    protected ?array $memoizedScorecards = null;
    protected ?string $memoizedScorecardsKey = null;
    protected ?Client $memoizedSelectedClient = null;
    protected ?int $memoizedSelectedClientKey = null;
    protected ?Collection $memoizedClients = null;
    protected ?Collection $memoizedAssignableUsers = null;
    protected ?string $memoizedAssignableKey = null;

    protected function flushMemoizedData(): void
    {
        $this->memoizedInitiatives = null;
        $this->memoizedInitiativesKey = null;
        $this->memoizedSelectedInitiative = null;
        $this->memoizedSelectedInitiativeKey = null;
        $this->memoizedScorecards = null;
        $this->memoizedScorecardsKey = null;
        $this->memoizedSelectedClient = null;
        $this->memoizedSelectedClientKey = null;
        $this->memoizedAssignableUsers = null;
        $this->memoizedAssignableKey = null;
        $this->activeFindingCustomerDisplay = null;
    }

    protected function resolveSelectedClient(): ?Client
    {
        if (! $this->selectedClientId) {
            return null;
        }
        $cid = (int) $this->selectedClientId;
        if ($this->memoizedSelectedClientKey === $cid) {
            return $this->memoizedSelectedClient;
        }
        $this->memoizedSelectedClientKey = $cid;
        return $this->memoizedSelectedClient = Client::select(['id', 'name', 'is_internal', 'status', 'timezone', 'currency'])->find($cid);
    }

    public function getActiveFindingCustomerDisplay(): ?array
    {
        if ($this->activeFindingCustomerDisplay !== null) {
            return $this->activeFindingCustomerDisplay;
        }

        $findingId = $this->assignFindingId
            ?: ($this->createPmFindingId
            ?: ($this->resolveFindingId
            ?: $this->auditFindingId));

        if (! $findingId) {
            return null;
        }

        $finding = Finding::find($findingId);
        if (! $finding || ! $finding->account_identity_hash) {
            return null;
        }

        $user = Auth::user();
        if (! $user || (! $user->isSuperAdmin() && ! $user->canAccessClient((int) $finding->client_id))) {
            return null;
        }

        return app(CanonicalCustomerIdentityDisplayService::class)
            ->resolveForFinding($finding);
    }

    public function mount(): void
    {
        if (request()->has('createPmFindingId')) {
            $this->createPmFindingId = (int) request()->query('createPmFindingId');
            $this->openCreatePmModal($this->createPmFindingId);
        }
        if (request()->has('linkPmFindingId')) {
            $this->linkPmFindingId = (int) request()->query('linkPmFindingId');
            $this->openLinkPmModal($this->linkPmFindingId);
        }
        if (request()->has('selectedClientId')) {
            $this->selectedClientId = (int) request()->query('selectedClientId');
        }
        if (request()->has('selectedPillar')) {
            $this->selectedPillar = request()->query('selectedPillar');
        }
        if (request()->has('selectedInitiativeId')) {
            $this->selectedInitiativeId = request()->query('selectedInitiativeId');
        }
        if (request()->has('batchApproveInitiativeId')) {
            $this->batchApproveInitiativeId = request()->query('batchApproveInitiativeId');
            $this->openBatchApproveModal($this->batchApproveInitiativeId);
        }
        if (request()->has('assignFindingId')) {
            $this->openAssignModal((int) request()->query('assignFindingId'));
        }
        if (request()->has('resolveFindingId')) {
            $this->openResolveModal((int) request()->query('resolveFindingId'));
        }
        if (request()->has('auditFindingId')) {
            $this->openAuditModal((int) request()->query('auditFindingId'));
        }

        // Default to all clients (or first assigned client if restricted)
        $user = Auth::user();
        if ($user && ! $user->isSuperAdmin() && ! $this->selectedClientId) {
            $assigned = $user->getAssignedClientIds();
            if (! in_array('*', $assigned, true) && count($assigned) === 1) {
                $this->selectedClientId = (int) $assigned[0];
            }
        }
    }

    public function updatedSelectedClientId($value): void
    {
        $clientId = ! empty($value) ? (int) $value : null;
        $this->drillDownPage = 1;
        $this->expandedFindingIds = [];
        $this->flushMemoizedData();
        $this->dispatch('finding-client-filter-changed', selectedClientId: $clientId)->to(\App\Filament\Resources\FindingResource\Pages\ListFindings::class);
        $this->dispatch('finding-filter-changed', selectedClientId: $clientId, selectedPillar: $this->selectedPillar)->to(\App\Filament\Resources\FindingResource\Pages\ListFindings::class);
    }

    public function updatedSelectedPillar($value): void
    {
        $pillar = ! empty($value) ? $value : null;
        $this->drillDownPage = 1;
        $this->expandedFindingIds = [];
        $this->flushMemoizedData();
        $this->dispatch('finding-pillar-filter-changed', selectedPillar: $pillar)->to(\App\Filament\Resources\FindingResource\Pages\ListFindings::class);
        $this->dispatch('finding-filter-changed', selectedClientId: $this->selectedClientId ? (int) $this->selectedClientId : null, selectedPillar: $pillar)->to(\App\Filament\Resources\FindingResource\Pages\ListFindings::class);
    }

    #[On('finding-client-filter-changed')]
    public function handleExternalClientFilterChanged(?int $selectedClientId = null): void
    {
        if ($this->selectedClientId === $selectedClientId) {
            $this->skipRender();
            return;
        }

        $this->drillDownPage = 1;
        $this->expandedFindingIds = [];
        $this->flushMemoizedData();
        $this->selectedClientId = $selectedClientId;
    }

    #[On('finding-pillar-filter-changed')]
    public function handleExternalPillarFilterChanged(?string $selectedPillar = null): void
    {
        if ($this->selectedPillar === $selectedPillar) {
            $this->skipRender();
            return;
        }

        $this->drillDownPage = 1;
        $this->expandedFindingIds = [];
        $this->flushMemoizedData();
        $this->selectedPillar = $selectedPillar;
    }

    public function getClientsProperty(): Collection
    {
        if ($this->memoizedClients !== null) {
            return $this->memoizedClients;
        }

        $query = Client::where('status', 'active')->external()->orderBy('name');

        $user = Auth::user();
        if ($user && ! $user->isSuperAdmin()) {
            $assigned = $user->getAssignedClientIds();
            if (! in_array('*', $assigned, true)) {
                $query->whereIn('id', $assigned);
            }
        }

        return $this->memoizedClients = $query->pluck('name', 'id');
    }

    /**
     * Get team members authorized to work on the selected finding's customer.
     */
    public function getAssignableUsersProperty(): Collection
    {
        $key = ($this->assignFindingId ?? 'none') . ':' . ($this->selectedClientId ?? 'all') . ':' . (Auth::id() ?? '0');
        if ($this->memoizedAssignableUsers !== null && $this->memoizedAssignableKey === $key) {
            return $this->memoizedAssignableUsers;
        }

        $user = Auth::user();
        if (! $user) {
            return $this->memoizedAssignableUsers = collect();
        }

        $result = null;
        if ($this->assignFindingId) {
            $finding = Finding::find($this->assignFindingId);
            if ($finding) {
                if (! $user->isSuperAdmin() && ! $user->canAccessClient((int) $finding->client_id)) {
                    $result = collect();
                } else {
                    $result = User::getAuthorizedUsersForClient($finding->client_id)->pluck('name', 'id');
                }
            }
        }

        if ($result === null && $this->selectedClientId) {
            if (! $user->isSuperAdmin() && ! $user->canAccessClient((int) $this->selectedClientId)) {
                $result = collect();
            } else {
                $result = User::getAuthorizedUsersForClient($this->selectedClientId)->pluck('name', 'id');
            }
        }

        if ($result === null && ! $user->isSuperAdmin()) {
            $assigned = $user->getAssignedClientIds();
            if (! in_array('*', $assigned, true)) {
                $result = collect($assigned)
                    ->flatMap(fn ($cid) => User::getAuthorizedUsersForClient((int) $cid))
                    ->unique('id')
                    ->sortBy('name')
                    ->pluck('name', 'id');
            }
        }

        $this->memoizedAssignableKey = $key;
        return $this->memoizedAssignableUsers = ($result ?? User::orderBy('name')->pluck('name', 'id'));
    }

    public function getUsersProperty(): Collection
    {
        return $this->getAssignableUsersProperty();
    }

    public function getInitiativesProperty(): Collection
    {
        $cacheKey = ($this->selectedClientId ?? 'all') . ':' . ($this->selectedPillar ?? 'all') . ':' . (Auth::id() ?? '0');
        if ($this->memoizedInitiatives !== null && $this->memoizedInitiativesKey === $cacheKey) {
            return $this->memoizedInitiatives;
        }

        /** @var FindingDashboardCacheService $cacheService */
        $cacheService = app(FindingDashboardCacheService::class);

        $client = $this->resolveSelectedClient();

        $this->memoizedInitiativesKey = $cacheKey;
        return $this->memoizedInitiatives = $cacheService->getInitiativeSummaries($client, $this->selectedPillar);
    }

    public function getObjectiveScorecardsProperty(): array
    {
        if (! in_array($this->selectedPillar, [null, '', FindingPillar::BusinessPerformance->value], true)) {
            return [];
        }

        $key = ($this->selectedClientId ?? 'all') . ':' . (Auth::id() ?? '0');
        if ($this->memoizedScorecards !== null && $this->memoizedScorecardsKey === $key) {
            return $this->memoizedScorecards;
        }

        /** @var FindingDashboardCacheService $cacheService */
        $cacheService = app(FindingDashboardCacheService::class);
        $client = $this->resolveSelectedClient();

        $this->memoizedScorecardsKey = $key;
        return $this->memoizedScorecards = $cacheService->getObjectiveScorecards($client);
    }

    public function getSelectedInitiativeProperty(): ?array
    {
        if (! $this->selectedInitiativeId) {
            return null;
        }

        $expandedKey = implode(',', $this->expandedFindingIds);
        $key = ($this->selectedClientId ?? 'all') . ':' . ($this->selectedPillar ?? 'all') . ':' . $this->selectedInitiativeId . ':p' . $this->drillDownPage . ':e' . $expandedKey . ':' . (Auth::id() ?? '0');
        if ($this->memoizedSelectedInitiative !== null && $this->memoizedSelectedInitiativeKey === $key) {
            return $this->memoizedSelectedInitiative;
        }

        /** @var InitiativeAggregationService $service */
        $service = app(InitiativeAggregationService::class);
        $client = $this->resolveSelectedClient();
        $precomputedSummary = $this->getInitiativesProperty()->firstWhere('id', $this->selectedInitiativeId);

        $this->memoizedSelectedInitiativeKey = $key;
        return $this->memoizedSelectedInitiative = $service->getInitiativeDrillDown(
            initiativeId: $this->selectedInitiativeId,
            client: $client,
            pillarFilter: $this->selectedPillar,
            page: $this->drillDownPage,
            perPage: 20,
            expandedFindingIds: $this->expandedFindingIds,
            precomputedSummary: is_array($precomputedSummary) ? $precomputedSummary : null
        );
    }

    public function getAuditFindingProperty(): ?Finding
    {
        if (! $this->auditFindingId) {
            return null;
        }

        $finding = Finding::with(['responsibleUser', 'approvedByUser', 'dismissedByUser'])->find($this->auditFindingId);
        if ($finding) {
            $this->authorizeFindingAccess($finding, 'view');
        }

        return $finding;
    }

    /**
     * Enforce customer-level authorization for finding interactions.
     */
    protected function authorizeFindingAccess(Finding $finding, string $action = 'update'): void
    {
        $user = Auth::user();
        if (! $user) {
            throw new \Illuminate\Auth\Access\AuthorizationException('Unauthenticated.');
        }

        if ($user->isSuperAdmin()) {
            return;
        }

        if (! $user->canAccessClient($finding->client_id)) {
            throw new \Illuminate\Auth\Access\AuthorizationException("Unauthorized access to customer {$finding->client_id} finding.");
        }
    }

    public function openDrillDown(string $initiativeId): void
    {
        $initiative = $this->getInitiativesProperty()->firstWhere('id', $initiativeId);
        if (! $initiative) {
            throw new \Illuminate\Auth\Access\AuthorizationException("Initiative {$initiativeId} not found or unauthorized.");
        }

        $user = Auth::user();
        if ($user && ! $user->isSuperAdmin() && ! empty($initiative['client_id'])) {
            if (! $user->canAccessClient((int) $initiative['client_id'])) {
                throw new \Illuminate\Auth\Access\AuthorizationException("Unauthorized access to customer {$initiative['client_id']} initiatives.");
            }
        }

        $this->selectedInitiativeId = $initiativeId;
        $this->drillDownPage = 1;
        $this->expandedFindingIds = [];
        $this->memoizedSelectedInitiative = null;
        $this->memoizedSelectedInitiativeKey = null;
    }

    public function closeDrillDown(): void
    {
        $this->selectedInitiativeId = null;
        $this->drillDownPage = 1;
        $this->expandedFindingIds = [];
        $this->memoizedSelectedInitiative = null;
        $this->memoizedSelectedInitiativeKey = null;
    }

    public function nextDrillDownPage(): void
    {
        $totalPages = (int) ($this->getSelectedInitiativeProperty()['pagination']['total_pages'] ?? 1);
        $this->drillDownPage = min(max(1, $totalPages), $this->drillDownPage + 1);
        $this->expandedFindingIds = [];
        $this->memoizedSelectedInitiative = null;
        $this->memoizedSelectedInitiativeKey = null;
    }

    public function prevDrillDownPage(): void
    {
        $this->drillDownPage = max(1, $this->drillDownPage - 1);
        $this->expandedFindingIds = [];
        $this->memoizedSelectedInitiative = null;
        $this->memoizedSelectedInitiativeKey = null;
    }

    public function gotoDrillDownPage(int $page): void
    {
        $this->drillDownPage = max(1, $page);
        $this->expandedFindingIds = [];
        $this->memoizedSelectedInitiative = null;
        $this->memoizedSelectedInitiativeKey = null;
    }

    public function toggleExpandFinding(int $findingId): void
    {
        $finding = Finding::findOrFail($findingId);
        $this->authorizeFindingAccess($finding, 'view');

        if (in_array($findingId, $this->expandedFindingIds, true)) {
            $this->expandedFindingIds = array_values(array_diff($this->expandedFindingIds, [$findingId]));
        } else {
            $this->expandedFindingIds[] = $findingId;
        }

        $this->memoizedSelectedInitiative = null;
        $this->memoizedSelectedInitiativeKey = null;
    }

    public function reviewFinding(int $findingId): void
    {
        $finding = Finding::findOrFail($findingId);
        $this->authorizeFindingAccess($finding, 'update');

        $user = Auth::user();
        $finding->transitionTo(FindingStatus::UnderReview, $user, 'Reviewed in Initiative Management Console');
        $this->flushMemoizedData();

        $displayTitle = app(CanonicalCustomerIdentityDisplayService::class)->formatFindingTitle($finding);

        Notification::make()
            ->title('Finding Marked Under Review')
            ->body("Account {$displayTitle} is now under review.")
            ->success()
            ->send();
    }

    public function approveFinding(int $findingId): void
    {
        $finding = Finding::findOrFail($findingId);
        $this->authorizeFindingAccess($finding, 'approve');

        $user = Auth::user();
        $finding->transitionTo(FindingStatus::Approved, $user, 'Approved in Initiative Management Console');
        $this->flushMemoizedData();
        $displayTitle = app(CanonicalCustomerIdentityDisplayService::class)->formatFindingTitle($finding);

        Notification::make()
            ->title('Finding Approved')
            ->body("Account {$displayTitle} approved for sales engagement.")
            ->success()
            ->send();
    }

    public function acknowledgeFinding(int $findingId, bool $includeInReview = false): void
    {
        $finding = Finding::findOrFail($findingId);
        $this->authorizeFindingAccess($finding, 'update');

        $finding->acknowledgeAchievement(Auth::user(), null, $includeInReview);
        $this->flushMemoizedData();
        app(FindingDashboardCacheService::class)->invalidateForClient((int) $finding->client_id);

        Notification::make()
            ->title('Achievement Acknowledged')
            ->body("Performance finding '{$finding->title}' acknowledged" . ($includeInReview ? ' and flagged for client review.' : '.'))
            ->success()
            ->send();
    }

    public function toggleClientReview(int $findingId): void
    {
        $finding = Finding::findOrFail($findingId);
        $this->authorizeFindingAccess($finding, 'update');

        $included = $finding->toggleClientReviewInclusion(Auth::user());
        $this->flushMemoizedData();
        app(FindingDashboardCacheService::class)->invalidateForClient((int) $finding->client_id);

        Notification::make()
            ->title($included ? 'Added to Client Review' : 'Removed from Client Review')
            ->body($included ? 'Flagged for inclusion in customer business review / QBR packs.' : 'Removed from customer review highlights.')
            ->success()
            ->send();
    }

    public function openAssignModal(int $findingId): void
    {
        $finding = Finding::findOrFail($findingId);
        $this->authorizeFindingAccess($finding, 'update');

        $this->assignFindingId = $findingId;
        $this->assigneeUserId = $finding->responsible_user_id ?? Auth::id();
        $this->assignTargetRole = $finding->target_role ?? 'sales';
        $this->assignNotes = null;
        $this->activeFindingCustomerDisplay = app(CanonicalCustomerIdentityDisplayService::class)->resolveForFinding($finding);
    }

    public function closeAssignModal(): void
    {
        $this->assignFindingId = null;
        $this->assigneeUserId = null;
        $this->assignTargetRole = 'sales';
        $this->assignNotes = null;
        $this->activeFindingCustomerDisplay = null;
    }

    public function confirmAssign(): void
    {
        if (! $this->assignFindingId || ! $this->assigneeUserId) {
            return;
        }

        $finding = Finding::findOrFail($this->assignFindingId);
        $this->authorizeFindingAccess($finding, 'update');

        $currentUser = Auth::user();
        $assignee = User::findOrFail($this->assigneeUserId);

        // Enforce that assignee is authorized for this customer
        $eligible = User::getAuthorizedUsersForClient($finding->client_id);
        if (! $eligible->contains('id', $assignee->id)) {
            $this->addError('assigneeUserId', "User {$assignee->name} is not authorized to work on this customer.");
            return;
        }

        $finding->transitionTo(FindingStatus::Assigned, $currentUser, $this->assignNotes, $assignee);

        if ($this->assignTargetRole) {
            $finding->update(['target_role' => $this->assignTargetRole]);
        }

        $this->flushMemoizedData();
        $this->closeAssignModal();

        $displayTitle = app(CanonicalCustomerIdentityDisplayService::class)->formatFindingTitle($finding);

        Notification::make()
            ->title('Finding Assigned')
            ->body("Account {$displayTitle} successfully assigned to {$assignee->name}.")
            ->success()
            ->send();
    }

    public function openCreatePmModal(int $findingId): void
    {
        $finding = Finding::with(['client', 'pmWorkItem'])->findOrFail($findingId);
        $this->authorizeFindingAccess($finding, 'update');

        if (! in_array($finding->status, [FindingStatus::Approved, FindingStatus::Accepted], true)) {
            Notification::make()
                ->title('Approval Required')
                ->body('PM work items can only be created after the initiative or finding has been officially approved.')
                ->warning()
                ->send();
            return;
        }

        if ($finding->pm_work_item_id && $finding->pmWorkItem) {
            Notification::make()
                ->title('Already Linked')
                ->body("This finding is already linked to PM work item {$finding->pmWorkItem->external_item_key}.")
                ->info()
                ->send();
            return;
        }

        $resolver = app(CanonicalCustomerIdentityDisplayService::class);
        $display = $resolver->resolveForFinding($finding);
        $this->createPmFindingId = $findingId;
        $this->createPmTitle = "[{$finding->client->name}] " . $resolver->formatFindingTitle($finding, $display);
        $this->activeFindingCustomerDisplay = $display;
        $accountLabel = $display['primary_name'] ?? ($display['customer_id'] ? "Customer #{$display['customer_id']}" : ($display['short_hash'] ? "Account #{$display['short_hash']}" : ($finding->metadata_json['account_label'] ?? 'Target Account')));
        $currency = \App\Support\CommerceCurrency::resolveForClient($finding->client_id);
        $revenue = $finding->estimated_revenue_impact ? \App\Support\CommerceCurrency::format((float) $finding->estimated_revenue_impact, $currency) : 'N/A';

        $this->createPmDescription = "### Commercial Opportunity Summary\n\n"
            . "**Account:** {$accountLabel}\n"
            . (! empty($display['customer_email']) ? "**Recorded Contact Email:** {$display['customer_email']}\n" : '')
            . "**Opportunity Value:** {$revenue}\n"
            . "**Strategic Pillar:** " . ($finding->finding_pillar?->label() ?? 'Growth Opportunity') . "\n\n"
            . "### Description\n"
            . $resolver->formatFindingDescription($finding, $display) . "\n\n"
            . "### Recommended Next Actions\n"
            . "- Review historical purchasing cadence\n"
            . "- Coordinate outreach with client account team\n"
            . "- Record engagement notes and monitor subsequent order placement\n";

        $this->createPmPriority = 'Medium';
        $this->createPmIssueType = 'Task';

        $defaultProject = PmProject::where('client_id', $finding->client_id)->where('is_active', true)->first();
        $this->createPmProjectId = $defaultProject?->id;
    }

    public function closeCreatePmModal(): void
    {
        $this->createPmFindingId = null;
        $this->createPmProjectId = null;
        $this->createPmTitle = null;
        $this->createPmDescription = null;
        $this->activeFindingCustomerDisplay = null;
    }

    public function confirmCreatePmWorkItem(): void
    {
        if (! $this->createPmFindingId || ! $this->createPmProjectId) {
            $this->addError('createPmProjectId', 'Please select a PM project.');
            return;
        }

        $finding = Finding::findOrFail($this->createPmFindingId);
        $this->authorizeFindingAccess($finding, 'update');

        $project = PmProject::findOrFail($this->createPmProjectId);

        if ((int) $project->client_id !== (int) $finding->client_id) {
            $this->addError('createPmProjectId', 'Selected project does not belong to this customer.');
            return;
        }

        try {
            /** @var ProjectManagementProvider $provider */
            $provider = app(ProjectManagementProvider::class);
            $currentUser = Auth::user();

            $workItem = $provider->createWorkItem($project, [
                'finding'     => $finding,
                'title'       => $this->createPmTitle,
                'description' => $this->createPmDescription,
                'priority'    => $this->createPmPriority,
                'issue_type'  => $this->createPmIssueType,
            ], $currentUser);

            $finding->transitionExecutionState(
                FindingExecutionStatus::Assigned,
                'forge_ui',
                $currentUser,
                "Created Jira work item {$workItem->external_item_key}"
            );

            $this->closeCreatePmModal();

            Notification::make()
                ->title('Jira Work Item Created')
                ->body("Created {$workItem->external_item_key} in project {$project->name}.")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            Log::error("Failed to create PM work item: " . $e->getMessage());
            $this->addError('createPmTitle', 'Failed to create Jira issue: ' . $e->getMessage());
        }
    }

    public function openLinkPmModal(int $findingId): void
    {
        $finding = Finding::findOrFail($findingId);
        $this->authorizeFindingAccess($finding, 'update');

        $this->linkPmFindingId = $findingId;
        $this->linkPmWorkItemId = null;
    }

    public function closeLinkPmModal(): void
    {
        $this->linkPmFindingId = null;
        $this->linkPmWorkItemId = null;
    }

    public function confirmLinkPmWorkItem(): void
    {
        if (! $this->linkPmFindingId || ! $this->linkPmWorkItemId) {
            $this->addError('linkPmWorkItemId', 'Please select a PM work item to link.');
            return;
        }

        $finding = Finding::findOrFail($this->linkPmFindingId);
        $this->authorizeFindingAccess($finding, 'update');

        $workItem = PmWorkItem::findOrFail($this->linkPmWorkItemId);

        try {
            /** @var FindingPmSyncService $syncService */
            $syncService = app(FindingPmSyncService::class);
            $syncService->linkFindingToWorkItem($finding, $workItem, Auth::user());

            $this->closeLinkPmModal();

            Notification::make()
                ->title('Work Item Linked')
                ->body("Successfully linked finding to {$workItem->external_item_key}.")
                ->success()
                ->send();
        } catch (\Throwable $e) {
            $this->addError('linkPmWorkItemId', $e->getMessage());
        }
    }

    public function getProjectsForCreatePmProperty(): Collection
    {
        if (! $this->createPmFindingId) {
            return collect();
        }
        $finding = Finding::find($this->createPmFindingId);
        if (! $finding) {
            return collect();
        }
        $user = Auth::user();
        if (! $user || (! $user->isSuperAdmin() && ! $user->canAccessClient((int) $finding->client_id))) {
            return collect();
        }
        return PmProject::where('client_id', $finding->client_id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    public function getWorkItemsForLinkPmProperty(): Collection
    {
        if (! $this->linkPmFindingId) {
            return collect();
        }
        $finding = Finding::find($this->linkPmFindingId);
        if (! $finding) {
            return collect();
        }
        $user = Auth::user();
        if (! $user || (! $user->isSuperAdmin() && ! $user->canAccessClient((int) $finding->client_id))) {
            return collect();
        }
        return PmWorkItem::where('client_id', $finding->client_id)
            ->orderByDesc('id')
            ->limit(50)
            ->get();
    }

    public function openResolveModal(int $findingId): void
    {
        $finding = Finding::findOrFail($findingId);
        $this->authorizeFindingAccess($finding, 'update');

        $this->resolveFindingId = $findingId;
        $this->resolutionNotes = null;
        $this->businessOutcome = 'reorder_secured';
        $this->activeFindingCustomerDisplay = app(CanonicalCustomerIdentityDisplayService::class)->resolveForFinding($finding);
    }

    public function closeResolveModal(): void
    {
        $this->resolveFindingId = null;
        $this->resolutionNotes = null;
        $this->businessOutcome = 'reorder_secured';
        $this->activeFindingCustomerDisplay = null;
    }

    public function confirmResolve(): void
    {
        if (! $this->resolveFindingId) {
            return;
        }

        $finding = Finding::findOrFail($this->resolveFindingId);
        $this->authorizeFindingAccess($finding, 'update');

        $cleanNotes = trim((string) $this->resolutionNotes);
        if (empty($cleanNotes) || strlen($cleanNotes) < 10) {
            $this->addError('resolutionNotes', 'Please provide meaningful action notes (minimum 10 characters) detailing the action taken.');
            return;
        }

        $currentUser = Auth::user();
        $finding->transitionTo(FindingStatus::Resolved, $currentUser, $cleanNotes, null, $this->businessOutcome);
        $this->flushMemoizedData();

        $displayTitle = app(CanonicalCustomerIdentityDisplayService::class)->formatFindingTitle($finding);
        $this->closeResolveModal();

        Notification::make()
            ->title('Action Marked Completed')
            ->body("Commercial action recorded for {$displayTitle}. Transferred to outcome observation window (no revenue recovery is assumed).")
            ->success()
            ->send();
    }

    public function openDismissModal(int $findingId): void
    {
        $finding = Finding::findOrFail($findingId);
        $this->authorizeFindingAccess($finding, 'update');

        $this->dismissFindingId = $findingId;
        $this->dismissalReason = null;
    }

    public function closeDismissModal(): void
    {
        $this->dismissFindingId = null;
        $this->dismissalReason = null;
    }

    public function confirmDismiss(): void
    {
        if (! $this->dismissFindingId) {
            return;
        }

        $finding = Finding::findOrFail($this->dismissFindingId);
        $this->authorizeFindingAccess($finding, 'update');

        $cleanReason = trim((string) $this->dismissalReason);
        if (empty($cleanReason)) {
            $this->addError('dismissalReason', 'Please specify a dismissal reason.');
            return;
        }

        $currentUser = Auth::user();
        $finding->transitionTo(FindingStatus::Dismissed, $currentUser, $cleanReason);
        $this->flushMemoizedData();

        $displayTitle = app(CanonicalCustomerIdentityDisplayService::class)->formatFindingTitle($finding);
        $this->closeDismissModal();

        Notification::make()
            ->title('Finding Dismissed')
            ->body("Account {$displayTitle} dismissed.")
            ->info()
            ->send();
    }

    public function openAuditModal(int $findingId): void
    {
        $finding = Finding::findOrFail($findingId);
        $this->authorizeFindingAccess($finding, 'view');

        $this->auditFindingId = $findingId;
        $this->activeFindingCustomerDisplay = app(CanonicalCustomerIdentityDisplayService::class)->resolveForFinding($finding);
    }

    public function closeAuditModal(): void
    {
        $this->auditFindingId = null;
        $this->activeFindingCustomerDisplay = null;
    }

    /**
     * Open the Batch Approval Confirmation Modal with verified safeguards.
     */
    public function openBatchApproveModal(string $initiativeId): void
    {
        $initiative = $this->getInitiativesProperty()->firstWhere('id', $initiativeId);
        if (! $initiative) {
            throw new \Illuminate\Auth\Access\AuthorizationException("Initiative {$initiativeId} not found or unauthorized.");
        }

        if (empty($initiative['batch_action_allowed'])) {
            Notification::make()
                ->title('Batch Action Not Permitted')
                ->body('This initiative contains operational or diagnostic findings requiring individual team reviews.')
                ->warning()
                ->send();
            return;
        }

        $user = Auth::user();
        if ($user && ! $user->isSuperAdmin() && ! empty($initiative['client_id'])) {
            if (! $user->canAccessClient((int) $initiative['client_id'])) {
                throw new \Illuminate\Auth\Access\AuthorizationException("Unauthorized access to customer {$initiative['client_id']}.");
            }
        }

        $findingIds = $initiative['finding_ids'] ?? collect($initiative['accounts'] ?? [])->pluck('finding_id')->toArray();
        $findings = Finding::whereIn('id', $findingIds)->get();

        /** @var InitiativeAggregationService $service */
        $service = app(InitiativeAggregationService::class);

        $provenEligible = $findings->filter(function (Finding $f) use ($service) {
            return in_array($f->status?->value ?? (string)$f->status, [
                FindingStatus::New->value,
                FindingStatus::UnderReview->value,
                FindingStatus::Investigating->value,
            ], true) && ! $service->isProvisionalFinding($f);
        });

        $provisional = $findings->filter(fn (Finding $f) => $service->isProvisionalFinding($f));

        $alreadyApproved = $findings->filter(function (Finding $f) {
            return in_array($f->status?->value ?? (string)$f->status, [
                FindingStatus::Approved->value,
                FindingStatus::Assigned->value,
                FindingStatus::Accepted->value,
            ], true);
        });

        $excluded = $findings->filter(function (Finding $f) {
            return in_array($f->status?->value ?? (string)$f->status, [
                FindingStatus::Resolved->value,
                FindingStatus::Dismissed->value,
                FindingStatus::Ignored->value,
            ], true);
        });

        $this->batchApproveSummary = [
            'initiative_id'         => $initiativeId,
            'initiative_title'      => $initiative['initiative_title'],
            'client_name'           => $initiative['client_name'],
            'total_accounts'        => $findings->count(),
            'proven_eligible_count' => $provenEligible->count(),
            'proven_eligible_ids'   => $provenEligible->pluck('id')->toArray(),
            'provisional_count'     => $provisional->count(),
            'already_approved_count'=> $alreadyApproved->count(),
            'excluded_count'        => $excluded->count(),
        ];

        $this->batchApproveInitiativeId = $initiativeId;
    }

    public function closeBatchApproveModal(): void
    {
        $this->batchApproveInitiativeId = null;
        $this->batchApproveSummary = [];
    }

    /**
     * Execute Batch Approval on proven eligible findings with concurrency and eligibility checks.
     */
    public function confirmBatchApprove(): void
    {
        if (! $this->batchApproveInitiativeId || empty($this->batchApproveSummary)) {
            return;
        }

        $eligibleIds = $this->batchApproveSummary['proven_eligible_ids'] ?? [];
        $currentUser = Auth::user();

        $count = 0;
        $skipped = 0;
        $touchedClientIds = [];

        \Illuminate\Support\Facades\DB::transaction(function () use ($eligibleIds, $currentUser, &$count, &$skipped, &$touchedClientIds) {
            /** @var InitiativeAggregationService $service */
            $service = app(InitiativeAggregationService::class);

            $findings = Finding::whereIn('id', $eligibleIds)->lockForUpdate()->get();

            foreach ($findings as $finding) {
                // Safeguard: Ensure record has NOT changed eligibility between opening confirmation and submitting
                $isStillEligible = in_array($finding->status?->value ?? (string)$finding->status, [
                    FindingStatus::New->value,
                    FindingStatus::UnderReview->value,
                    FindingStatus::Investigating->value,
                ], true) && ! $service->isProvisionalFinding($finding);

                if (! $isStillEligible) {
                    $skipped++;
                    continue;
                }

                $this->authorizeFindingAccess($finding, 'approve');
                $finding->transitionTo(FindingStatus::Approved, $currentUser, 'Batch approved via Initiative Console');
                if ($finding->client_id) {
                    $touchedClientIds[] = (int) $finding->client_id;
                }
                $count++;
            }
        });

        if (! empty($touchedClientIds)) {
            app(FindingDashboardCacheService::class)->invalidateForClients($touchedClientIds);
        }

        $provisionalCount = $this->batchApproveSummary['provisional_count'] ?? 0;
        $this->flushMemoizedData();
        $this->closeBatchApproveModal();

        Notification::make()
            ->title('Batch Approval Complete')
            ->body("Approved {$count} proven repeat account(s). {$provisionalCount} provisional account(s) skipped for manual review" . ($skipped > 0 ? " ({$skipped} changed status)." : "."))
            ->success()
            ->send();
    }

    /**
     * Direct action for batch approval with safeguards applied.
     */
    public function approveAllInInitiative(string $initiativeId): void
    {
        $this->openBatchApproveModal($initiativeId);
        $this->confirmBatchApprove();
    }
}
