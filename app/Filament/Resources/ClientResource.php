<?php

namespace App\Filament\Resources;

use App\Enums\ClientStatus;
use App\Filament\Resources\ClientResource\Pages;
use App\Filament\Resources\ClientResource\RelationManagers;
use App\Models\Client;
use App\Models\ClientFindingConfiguration;
use App\Models\User;
use App\Services\Intelligence\FindingRulePreviewer;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class ClientResource extends Resource
{
    protected static ?string $model = Client::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-office-2';

    protected static ?string $navigationGroup = 'Clients';

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'name';

    public static function canViewAny(): bool
    {
        /** @var User|null $user */
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        // Hide Clients management resource from external users
        if (! $user->isInternalStaff()) {
            return false;
        }

        return $user->hasPermission('clients.view_any') || $user->hasPermission('clients.view');
    }

    public static function canCreate(): bool
    {
        /** @var User|null $user */
        $user = auth()->user();

        return $user instanceof User && $user->isInternalStaff() && $user->hasPermission('clients.create');
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        /** @var User|null $user */
        $user = auth()->user();

        return $user instanceof User
            && $user->isInternalStaff()
            && $user->can('update', $record);
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        /** @var User|null $user */
        $user = auth()->user();

        return $user instanceof User
            && $user->isInternalStaff()
            && $user->can('delete', $record);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        /** @var User|null $currentUser */
        $currentUser = Auth::user();

        if (! $currentUser || $currentUser->isSuperAdmin()) {
            return $query;
        }

        $assignedIds = $currentUser->getAssignedClientIds();

        return $query->whereIn('id', $assignedIds);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Tabs::make('Client')
                ->tabs([

                    // ── Tab 1: Details ───────────────────────────────
                    Forms\Components\Tabs\Tab::make('Details')
                        ->icon('heroicon-o-information-circle')
                        ->schema([
                            Forms\Components\Section::make('Client Information')
                                ->schema([
                                    Forms\Components\TextInput::make('name')
                                        ->required()
                                        ->maxLength(255)
                                        ->columnSpan(2),

                                    Forms\Components\TextInput::make('industry')
                                        ->maxLength(255),

                                    Forms\Components\TextInput::make('platform_type')
                                        ->label('Primary Platform')
                                        ->maxLength(255)
                                        ->placeholder('Shopify, Adobe Commerce, etc.'),

                                    Forms\Components\TextInput::make('jira_project_key')
                                        ->label('Jira Project Key')
                                        ->placeholder('e.g. TECH')
                                        ->maxLength(50)
                                        ->nullable(),

                                    Forms\Components\Select::make('status')
                                        ->options(collect(ClientStatus::cases())->mapWithKeys(
                                            fn ($case) => [$case->value => $case->label()]
                                        ))
                                        ->default(ClientStatus::Active->value)
                                        ->required(),

                                    Forms\Components\Select::make('project_lead_id')
                                        ->label('Project Lead')
                                        ->relationship('projectLead', 'name')
                                        ->searchable()
                                        ->preload()
                                        ->nullable(),

                                    Forms\Components\Textarea::make('notes')
                                        ->rows(4)
                                        ->columnSpanFull(),
                                ])
                                ->columns(2),
                        ]),

                    // ── Tab 2: Monitoring Profile ────────────────────
                    Forms\Components\Tabs\Tab::make('Monitoring Profile')
                        ->icon('heroicon-o-chart-bar')
                        ->schema([

                            // Business Context
                            Forms\Components\Textarea::make('business_context')
                                ->label('Business Context')
                                ->helperText('Describe this client\'s business model, key goals, seasonal patterns, and anything the AI analyst should know when generating recommendations.')
                                ->placeholder('e.g. B2B wholesale supplier. High AOV ($500+), low order volume (~20/day). Peak season is Q4. Primary concern: mobile cart abandonment.')
                                ->rows(4)
                                ->columnSpanFull(),

                            // Built-in Detectors Toggle
                            Forms\Components\Toggle::make('monitoring_config.disable_builtin_detectors')
                                ->label('Disable Built-in Anomaly Detectors')
                                ->helperText('When enabled, built-in single-metric trend detectors (revenue drops, clarity spikes, checkout drops) are turned off. Only custom finding rules from the Findings Rules tab will evaluate.')
                                ->default(false)
                                ->columnSpanFull(),

                            // Findings Comparison Period
                            Forms\Components\Select::make('findings_comparison_period')
                                ->label('Findings Comparison Period')
                                ->helperText('How the findings engine compares metrics: current N days vs prior N days.')
                                ->options([
                                    7 => 'Week over Week (7 days)',
                                    14 => 'Bi-weekly (14 days)',
                                    30 => 'Month over Month (30 days)',
                                    365 => 'Year over Year / 12 Months (365 days)',
                                ])
                                ->default(7)
                                ->required()
                                ->columnSpan(1),

                            // Threshold Overrides
                            Forms\Components\Repeater::make('monitoring_config.thresholds')
                                ->label('Alert Threshold Overrides')
                                ->helperText('Only add overrides here — metrics not listed use the global defaults (10% for revenue, 20% for behavioral).')
                                ->schema([
                                    Forms\Components\Select::make('metric')
                                        ->label('Metric')
                                        ->options([
                                            'revenue_decrease' => 'Revenue Drop',
                                            'revenue_increase' => 'Revenue Spike',
                                            'conversion_decrease' => 'Conversion Rate Drop',
                                            'conversion_increase' => 'Conversion Rate Spike',
                                            'aov_change' => 'AOV Change',
                                            'returning_customer_decrease' => 'Returning Customer Drop',
                                            'return_rate_decrease' => 'Return Rate Drop',
                                            'rage_clicks_increase' => 'Rage Clicks Spike',
                                            'dead_clicks_increase' => 'Dead Clicks Spike',
                                            'quickbacks_increase' => 'Quick Backs Spike',
                                            'script_errors_increase' => 'Script Errors Spike',
                                            'error_clicks_increase' => 'Error Clicks Spike',
                                            'friction_score_increase' => 'Friction Score Spike',
                                            'lcp_increase' => 'LCP Degradation',
                                            'cls_increase' => 'CLS Degradation',
                                            'page_load_increase' => 'Page Load Degradation',
                                            'bounce_rate_increase' => 'Bounce Rate Spike',
                                            'out_of_stock_increase' => 'Out of Stock Spike',
                                            'low_stock_increase' => 'Low Stock Spike',
                                        ])
                                        ->required(),

                                    Forms\Components\TextInput::make('value')
                                        ->label('Threshold %')
                                        ->numeric()
                                        ->suffix('%')
                                        ->helperText('e.g. 15 means alert at 15% change')
                                        ->dehydrateStateUsing(fn ($state) => $state !== null ? round((float) $state / 100, 4) : null)
                                        ->afterStateHydrated(fn (Forms\Components\TextInput $component, $state) => $component->state($state !== null ? round((float) $state * 100) : null))
                                        ->required(),

                                    Forms\Components\Select::make('severity')
                                        ->label('Override Severity (optional)')
                                        ->options([
                                            'critical' => 'Critical',
                                            'high' => 'High',
                                            'medium' => 'Medium',
                                            'low' => 'Low',
                                        ]),
                                ])
                                ->columns(3)
                                ->defaultItems(0)
                                ->addActionLabel('Add Threshold Override')
                                ->collapsible()
                                ->cloneable(),

                            Forms\Components\Section::make('Commerce Order Qualification Policy')
                                ->description('Client-specific Magento/commerce order eligibility rules preserved independently of other monitoring settings.')
                                ->schema([
                                    Forms\Components\TagsInput::make('monitoring_config.order_settings.eligible_statuses')
                                        ->label('Eligible Order Statuses')
                                        ->placeholder('complete, processing, confirmed, paid_in_full')
                                        ->helperText('Terminal/fraud statuses (canceled, closed, fraud, holded, payment_review) remain blocked.')
                                        ->default(['complete', 'processing']),

                                    Forms\Components\TagsInput::make('monitoring_config.order_settings.excluded_statuses')
                                        ->label('Explicitly Excluded Statuses')
                                        ->placeholder('canceled, closed, holded, fraud, internalon')
                                        ->default(['canceled', 'closed', 'holded', 'fraud', 'test', 'duplicate', 'payment_review']),

                                    Forms\Components\TagsInput::make('monitoring_config.order_settings.b2b_credit_term_methods')
                                        ->label('B2B Credit-Term Payment Methods')
                                        ->placeholder('purchaseorder, checkmo, banktransfer, stripe_payments_invoice'),

                                    Forms\Components\TagsInput::make('monitoring_config.order_settings.b2b_authorized_statuses')
                                        ->label('B2B Full-Authorized Statuses')
                                        ->placeholder('confirmed'),

                                    Forms\Components\Toggle::make('monitoring_config.order_settings.allow_authorized_b2b_confirmed')
                                        ->label('Allow Fully-Authorized B2B Confirmed Orders')
                                        ->helperText('Qualifies processing-state orders whose payment authorization covers full order total before ERP invoicing.')
                                        ->default(false),

                                    Forms\Components\Toggle::make('monitoring_config.order_settings.allow_invoiced_pending_payment')
                                        ->label('Allow Invoiced B2B Pending-Payment Orders')
                                        ->helperText('Qualifies fully invoiced orders using configured B2B credit-term payment methods.')
                                        ->default(false),
                                ])
                                ->columns(2)
                                ->collapsible()
                                ->collapsed(),
                        ]),

                    // ── Tab 3: Findings Rules ─────────────────────────
                    Forms\Components\Tabs\Tab::make('Findings Rules')
                        ->icon('heroicon-o-adjustments-horizontal')
                        ->schema([
                            Forms\Components\Placeholder::make('findings_rules_preview')
                                ->label('')
                                ->content(function (?Client $record) {
                                    if (! $record) {
                                        return new HtmlString('<div class="p-4 text-sm text-gray-500">Save client first to manage findings rules.</div>');
                                    }
                                    $active = ClientFindingConfiguration::where('client_id', $record->id)->active()->first();
                                    $previewer = new FindingRulePreviewer;
                                    $preview = $active ? $previewer->generatePreview($active->configuration_json) : [];
                                    $detectorStatuses = app(\App\Services\Intelligence\DetectorExecutionTracker::class)->getClientDetectorStatusSummary($record);

                                    return view('filament.components.finding-rules-preview', [
                                        'preview'          => $preview,
                                        'config'           => $active,
                                        'detectorStatuses' => $detectorStatuses,
                                    ]);
                                })
                                ->columnSpanFull(),
                        ]),

                    // ── Tab 4: MCP Access & Usage ─────────────────────
                    Forms\Components\Tabs\Tab::make('MCP Access')
                        ->icon('heroicon-o-shield-check')
                        ->visible(fn () => auth()->user()?->isSuperAdmin() || auth()->user()?->hasPermission('platform_settings.manage') || auth()->user()?->hasPermission('clients.manage'))
                        ->schema([
                            Forms\Components\Section::make('Customer MCP Access Control')
                                ->description('Operational kill switch for external AI connectors (ChatGPT / Claude). Disabling immediately blocks all MCP endpoints and OAuth authorizations for this customer.')
                                ->schema([
                                    Forms\Components\Toggle::make('mcp_enabled')
                                        ->label('Enable MCP Endpoint Access')
                                        ->helperText('Defaults to disabled (fail-closed).')
                                        ->default(false),

                                    Forms\Components\Toggle::make('mcp_proposals_enabled')
                                        ->label('Enable Phase 3 Product Content Proposals (Review/Approve Only)')
                                        ->helperText('Allows authorized proposers and reviewers to draft, validate, approve, and reject content proposals using read-only catalog access while Magento write publication remains disabled.')
                                        ->default(false),

                                    Forms\Components\Toggle::make('mcp_writes_enabled')
                                        ->label('Enable Phase 3 Magento Content Publication (Live Writes)')
                                        ->helperText('Requires global MCP_WRITES_ENABLED=true, dedicated write token, and explicit mcp_content_publisher role.')
                                        ->default(false),

                                    Forms\Components\TextInput::make('slug')
                                        ->label('MCP Endpoint Slug')
                                        ->helperText('Customer-specific URL segment: /mcp/{slug}')
                                        ->alphaDash()
                                        ->maxLength(100)
                                        ->unique(ignoreRecord: true),

                                    Forms\Components\TextInput::make('mcp_disabled_reason')
                                        ->label('Disabled Reason (optional audit note)')
                                        ->maxLength(255)
                                        ->placeholder('e.g. Incident response or subscription paused'),

                                    Forms\Components\Placeholder::make('mcp_endpoint_preview')
                                        ->label('MCP Endpoint URL')
                                        ->content(fn (?Client $record): string => $record?->slug
                                            ? url("/mcp/{$record->slug}")
                                            : 'Save client to generate MCP endpoint URL.'),
                                ])
                                ->columns(2),

                            Forms\Components\Section::make('30-Day MCP Usage & API Telemetry Summary')
                                ->schema([
                                    Forms\Components\Placeholder::make('mcp_usage_summary')
                                        ->label('')
                                        ->content(function (?Client $record): HtmlString {
                                            if (! $record) {
                                                return new HtmlString('<div class="text-sm text-gray-500">Save client first to view MCP usage.</div>');
                                            }

                                            $summary = app(\App\Services\Mcp\McpUsageTracker::class)->summarizeForClient($record, 30);
                                            $consumable = $summary['consumable_tools'] ?? [];
                                            $protocol = $summary['protocol_traffic'] ?? [];
                                            $upstream = $summary['upstream_api'] ?? [];

                                            $html = '<div class="text-sm space-y-2">';
                                            $html .= '<div><strong>Consumable Tool Calls (30d):</strong> ' . (int) $summary['total_invocations']
                                                . ' (Commerce: ' . (int) ($consumable['commerce_invocations'] ?? 0)
                                                . ', Diagnostic: ' . (int) ($consumable['diagnostic_invocations'] ?? 0) . ')'
                                                . ' &middot; <strong>Successes:</strong> ' . (int) $summary['total_successes']
                                                . ' &middot; <strong>Errors:</strong> ' . (int) $summary['total_errors']
                                                . '</div>';

                                            $html .= '<div><strong>Protocol Traffic (non-billable):</strong> ' . (int) ($protocol['invocations'] ?? 0)
                                                . ' &middot; <strong>Outbound Magento API Calls:</strong> ' . (int) ($upstream['outbound_api_calls'] ?? 0)
                                                . ' &middot; <strong>Cache Hits/Misses:</strong> ' . (int) ($upstream['cache_hits'] ?? 0)
                                                . ' / ' . (int) ($upstream['cache_misses'] ?? 0)
                                                . '</div>';

                                            if ($summary['by_tool'] !== []) {
                                                $html .= '<div class="mt-2"><strong>By Tool:</strong> ';
                                                $parts = array_map(
                                                    static fn (array $row): string => e((string) $row['tool_name'])
                                                        . ' (' . (int) $row['invocations'] . ', API: ' . (int) ($row['outbound_api_calls'] ?? 0) . ')',
                                                    $summary['by_tool']
                                                );
                                                $html .= implode(', ', $parts) . '</div>';
                                            }

                                            $html .= '</div>';

                                            return new HtmlString($html);
                                        })
                                        ->columnSpanFull(),
                                ]),

                            Forms\Components\Section::make('Customer MCP Knowledge, Rules & Policy (Versioned)')
                                ->description('Active 3-layer customer configuration (AI Business Context, Deterministic Catalog Rules, Server-Side Operational Policy). Manage drafts, activation, and rollback from the header "MCP Catalog Rules" menu.')
                                ->visible(function (?Client $record): bool {
                                    $user = auth()->user();
                                    if (! $user instanceof User) {
                                        return false;
                                    }
                                    if ($user->isSuperAdmin() || $user->hasPermission('clients.manage')) {
                                        return true;
                                    }

                                    return $record instanceof Client
                                        && app(\App\Services\Mcp\McpAuthorizationService::class)->userHasMcpPermission($user, $record, 'mcp.config_view');
                                })
                                ->schema([
                                    Forms\Components\Placeholder::make('mcp_rules_summary')
                                        ->label('')
                                        ->content(function (?Client $record): HtmlString {
                                            if (! $record) {
                                                return new HtmlString('<div class="text-sm text-gray-500">Save client first to configure customer MCP rules.</div>');
                                            }

                                            $ctx = app(\App\Services\Mcp\McpCustomerContextService::class)->resolveForClient($record);
                                            $latestDraft = \Illuminate\Support\Facades\Schema::hasTable('client_mcp_configurations')
                                                ? \App\Models\ClientMcpConfiguration::query()->forClient($record->id)->draft()->orderByDesc('version')->first()
                                                : null;

                                            $versionLabel = $ctx['configuration_version'] !== null
                                                ? 'v' . (int) $ctx['configuration_version'] . ' (' . e((string) ($ctx['config_hash'] ? substr($ctx['config_hash'], 0, 12) : '')) . ')'
                                                : 'Default Neutral Policy (no custom version published)';
                                            $sharedCtx = filled($record->business_context) ? 'Configured in Monitoring Profile' : 'Empty';
                                            $stores = $ctx['policy']['allowed_store_views'] ?? [];
                                            $storesText = $stores !== [] ? implode(', ', $stores) : 'All active store views';
                                            $toolsCount = count((array) ($ctx['policy']['allowed_tools'] ?? []));
                                            $draftText = $latestDraft ? ('v' . (int) $latestDraft->version . ' pending review') : 'None';

                                            if ($record->isMcpWritesEnabled() && ! empty($ctx['policy']['writes_enabled'])) {
                                                $writeModeLabel = 'Live Publication Enabled (Human Approval Required)';
                                            } elseif ($record->isMcpProposalsEnabled() && (! empty($ctx['policy']['proposals_enabled']) || ! empty($ctx['policy']['writes_enabled']))) {
                                                $writeModeLabel = 'Proposal & Approval Mode Only (Magento Publication Disabled)';
                                            } else {
                                                $writeModeLabel = 'Read-Only Mode (Proposals & Writes Disabled)';
                                            }

                                            $html = '<div class="text-sm space-y-1">';
                                            $html .= '<div><strong>Active Version:</strong> ' . $versionLabel . ' &middot; <strong>Pending Draft:</strong> ' . e($draftText) . '</div>';
                                            $html .= '<div><strong>Shared Business Context:</strong> ' . e($sharedCtx) . ' &middot; <strong>Mode:</strong> ' . e($writeModeLabel) . '</div>';
                                            $html .= '<div><strong>Allowed Tools:</strong> ' . $toolsCount . ' tool(s) &middot; <strong>Store View Scope:</strong> ' . e($storesText) . ' &middot; <strong>Max Page Size:</strong> ' . (int) ($ctx['policy']['max_page_size'] ?? 25) . '</div>';
                                            $html .= '</div>';

                                            return new HtmlString($html);
                                        })
                                        ->columnSpanFull(),
                                ]),
                        ]),

                ])
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('name')
                    ->searchable()
                    ->sortable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make('industry')
                    ->searchable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('platform_type')
                    ->label('Platform')
                    ->toggleable(),

                Tables\Columns\BadgeColumn::make('status')
                    ->formatStateUsing(fn ($state) => $state instanceof ClientStatus ? $state->label() : $state)
                    ->colors([
                        'success' => ClientStatus::Active->value,
                        'gray' => ClientStatus::Inactive->value,
                        'warning' => ClientStatus::Onboarding->value,
                        'info' => ClientStatus::Paused->value,
                    ]),

                Tables\Columns\IconColumn::make('mcp_enabled')
                    ->label('MCP')
                    ->boolean()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('projectLead.name')
                    ->label('Project Lead')
                    ->placeholder('Unassigned')
                    ->sortable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make('open_findings_count')
                    ->label('Open Findings')
                    ->counts('openFindings')
                    ->badge()
                    ->color(fn ($state) => $state > 0 ? 'danger' : 'success')
                    ->visible(fn () => auth()->user()?->isSuperAdmin() || auth()->user()?->hasPermission('findings.view_any') || auth()->user()?->hasPermission('findings.view')),

                Tables\Columns\TextColumn::make('integrations_count')
                    ->label('Integrations')
                    ->counts('integrations')
                    ->badge()
                    ->color('primary'),

                Tables\Columns\TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->options(collect(ClientStatus::cases())->mapWithKeys(
                        fn ($case) => [$case->value => $case->label()]
                    )),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                Tables\Actions\EditAction::make(),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('name');
    }

    public static function getRelationManagers(): array
    {
        return [
            RelationManagers\IntegrationsRelationManager::class,
            RelationManagers\FindingsRelationManager::class,
            RelationManagers\DeploymentsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListClients::route('/'),
            'create' => Pages\CreateClient::route('/create'),
            'view' => Pages\ViewClient::route('/{record}'),
            'edit' => Pages\EditClient::route('/{record}/edit'),
        ];
    }
}
