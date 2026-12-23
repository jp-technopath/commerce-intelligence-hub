<?php

namespace App\Filament\Resources;

use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Jobs\TriggerIntegrationSync;
use App\Services\Connectors\GA4Connector;
use App\Filament\Resources\IntegrationResource\Pages;
use App\Filament\Resources\IntegrationResource\RelationManagers;
use App\Models\Integration;
use App\Models\McpAuditLog;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\HtmlString;

class IntegrationResource extends Resource
{
    protected static ?string $model = Integration::class;
    protected static ?string $navigationIcon = 'heroicon-o-link';
    protected static ?string $navigationGroup = 'Clients';
    protected static ?int $navigationSort = 2;

    public static function canViewAny(): bool
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();
        if (! $user || ! $user->isInternalStaff()) {
            return false;
        }

        if ($user->isSuperAdmin()) {
            return true;
        }

        return $user->hasPermission('integrations.view_any') || $user->hasPermission('integrations.view');
    }

    public static function canCreate(): bool
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();

        return $user !== null && $user->isInternalStaff() && $user->hasPermission('integrations.create');
    }

    public static function canEdit(\Illuminate\Database\Eloquent\Model $record): bool
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();

        return $user !== null && $user->isInternalStaff() && $user->can('update', $record);
    }

    public static function canDelete(\Illuminate\Database\Eloquent\Model $record): bool
    {
        /** @var \App\Models\User|null $user */
        $user = auth()->user();

        return $user !== null && $user->isInternalStaff() && $user->can('delete', $record);
    }

    public static function getEloquentQuery(): \Illuminate\Database\Eloquent\Builder
    {
        $query = parent::getEloquentQuery();
        /** @var \App\Models\User|null $currentUser */
        $currentUser = \Illuminate\Support\Facades\Auth::user();

        if (! $currentUser) {
            return $query->whereRaw('1 = 0');
        }

        if ($currentUser->isSuperAdmin()) {
            return $query;
        }

        if (! $currentUser->isInternalStaff()) {
            return $query->whereRaw('1 = 0');
        }

        $assignedClientIds = $currentUser->getAssignedClientIds();

        return $query->whereIn('client_id', $assignedClientIds);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Integration Details')
                ->schema([
                    Forms\Components\Select::make('client_id')
                        ->relationship('client', 'name')
                        ->searchable()
                        ->preload()
                        ->required(),

                    Forms\Components\Select::make('integration_type')
                        ->options(collect(IntegrationType::cases())->mapWithKeys(
                            fn ($case) => [$case->value => $case->label()]
                        ))
                        ->required()
                        ->live(),

                    Forms\Components\Select::make('status')
                        ->options(collect(IntegrationStatus::cases())->mapWithKeys(
                            fn ($case) => [$case->value => $case->label()]
                        ))
                        ->default(IntegrationStatus::Pending->value)
                        ->required(),
                ])
                ->columns(2),

            static::getCredentialsFormSchema(),

            static::getAdobeCommerceReadMcpSection(),

            static::getAdobeCommerceWriteMcpSection(),

            Forms\Components\Section::make('Settings')
                ->schema([
                    Forms\Components\KeyValue::make('settings_json')
                        ->label('Configuration')
                        ->columnSpanFull(),
                ])
                ->collapsed(),

            // ── Metrics to Monitor ──────────────────────────────────────────
            Forms\Components\Section::make('Metrics to Monitor')
                ->description('Select which metrics this integration should monitor. Only categories applicable to the selected integration type are shown.')
                ->schema([
                    // Commerce Metrics (Shopify, Adobe Commerce, GA4)
                    Forms\Components\CheckboxList::make('monitoring_config.enabled_metrics.commerce')
                        ->label('Commerce Metrics')
                        ->options([
                            'revenue'         => 'Revenue',
                            'orders'          => 'Orders',
                            'conversion_rate' => 'Conversion Rate',
                            'aov'             => 'Average Order Value',
                            'sessions'        => 'Sessions',
                            'new_customers'   => 'New Customers',
                            'return_rate'     => 'Customer Return Rate',
                        ])
                        ->default(['revenue', 'orders', 'conversion_rate', 'aov', 'sessions', 'new_customers', 'return_rate'])
                        ->columns(3)
                        ->visible(fn (Forms\Get $get) => in_array('commerce', \App\Enums\IntegrationType::tryFrom($get('integration_type'))?->metricCategories() ?? [])),

                    // Behavioral Metrics (Clarity)
                    Forms\Components\CheckboxList::make('monitoring_config.enabled_metrics.behavioral')
                        ->label('Behavioral Metrics')
                        ->options([
                            'rage_clicks'    => 'Rage Clicks',
                            'dead_clicks'    => 'Dead Clicks',
                            'quick_backs'    => 'Quick Backs',
                            'script_errors'  => 'Script Errors',
                            'error_clicks'   => 'Error Clicks',
                            'friction_score' => 'Friction Score',
                        ])
                        ->default(['rage_clicks', 'dead_clicks', 'quick_backs', 'script_errors', 'error_clicks', 'friction_score'])
                        ->columns(3)
                        ->visible(fn (Forms\Get $get) => in_array('behavioral', \App\Enums\IntegrationType::tryFrom($get('integration_type'))?->metricCategories() ?? [])),

                    // Performance Metrics (GA4, New Relic)
                    Forms\Components\CheckboxList::make('monitoring_config.enabled_metrics.performance')
                        ->label('Performance Metrics')
                        ->options([
                            'lcp'            => 'LCP (Largest Contentful Paint)',
                            'inp'            => 'INP (Interaction to Next Paint)',
                            'cls'            => 'CLS (Cumulative Layout Shift)',
                            'ttfb'           => 'TTFB (Time to First Byte)',
                            'page_load_time' => 'Page Load Time',
                            'bounce_rate'    => 'Bounce Rate',
                        ])
                        ->default(['lcp', 'inp', 'cls', 'ttfb', 'page_load_time', 'bounce_rate'])
                        ->columns(3)
                        ->helperText('Core Web Vitals and page speed metrics.')
                        ->visible(fn (Forms\Get $get) => in_array('performance', \App\Enums\IntegrationType::tryFrom($get('integration_type'))?->metricCategories() ?? [])),

                    // Inventory Metrics (Shopify, Adobe Commerce)
                    Forms\Components\CheckboxList::make('monitoring_config.enabled_metrics.inventory')
                        ->label('Inventory Metrics')
                        ->options([
                            'out_of_stock_count' => 'Out of Stock Count',
                            'low_stock_count'    => 'Low Stock Count',
                            'out_of_stock_rate'  => 'Out of Stock Rate',
                            'inventory_turnover' => 'Inventory Turnover',
                        ])
                        ->default(['out_of_stock_count', 'low_stock_count', 'out_of_stock_rate', 'inventory_turnover'])
                        ->columns(2)
                        ->visible(fn (Forms\Get $get) => in_array('inventory', \App\Enums\IntegrationType::tryFrom($get('integration_type'))?->metricCategories() ?? [])),

                    // Email Marketing Metrics (Klaviyo)
                    Forms\Components\CheckboxList::make('monitoring_config.enabled_metrics.email_marketing')
                        ->label('Email Marketing Metrics')
                        ->options([
                            'open_rate'    => 'Open Rate',
                            'click_rate'   => 'Click Rate',
                            'conversions'  => 'Conversions',
                            'revenue'      => 'Revenue',
                            'unsubscribes' => 'Unsubscribes',
                            'bounces'      => 'Bounces',
                        ])
                        ->default(['open_rate', 'click_rate', 'conversions', 'revenue', 'unsubscribes', 'bounces'])
                        ->columns(3)
                        ->visible(fn (Forms\Get $get) => in_array('email_marketing', \App\Enums\IntegrationType::tryFrom($get('integration_type'))?->metricCategories() ?? [])),

                    // Comparison Period
                    Forms\Components\Select::make('monitoring_config.comparison_period_days')
                        ->label('Comparison Period')
                        ->options([
                            '7'   => '7 Days',
                            '14'  => '14 Days',
                            '30'  => '30 Days',
                            '60'  => '60 Days',
                            '90'  => '90 Days',
                            '360' => '360 Days',
                            '365' => '12 Months (365 Days)',
                        ])
                        ->default('7')
                        ->helperText('How far back the engine looks when comparing current vs previous metrics for this integration.'),
                ])
                ->visible(fn (Forms\Get $get) => $get('integration_type') !== null)
                ->collapsible(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('client.name')
                    ->sortable()
                    ->searchable(),

                Tables\Columns\BadgeColumn::make('integration_type')
                    ->formatStateUsing(fn ($state) => $state instanceof IntegrationType ? $state->label() : $state),

                Tables\Columns\BadgeColumn::make('status')
                    ->formatStateUsing(fn ($state) => $state instanceof IntegrationStatus ? $state->label() : $state)
                    ->colors([
                        'success' => IntegrationStatus::Active->value,
                        'gray'    => IntegrationStatus::Inactive->value,
                        'danger'  => IntegrationStatus::Error->value,
                        'warning' => IntegrationStatus::Pending->value,
                    ]),

                Tables\Columns\TextColumn::make('last_sync_at')
                    ->label('Last Sync')
                    ->dateTime()
                    ->since()
                    ->placeholder('Never')
                    ->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('integration_type')
                    ->options(collect(IntegrationType::cases())->mapWithKeys(
                        fn ($case) => [$case->value => $case->label()]
                    )),
                Tables\Filters\SelectFilter::make('status')
                    ->options(collect(IntegrationStatus::cases())->mapWithKeys(
                        fn ($case) => [$case->value => $case->label()]
                    )),
            ])
            ->headerActions([
                Tables\Actions\Action::make('sync_all')
                    ->label('Sync All Integrations')
                    ->icon('heroicon-o-arrow-path')
                    ->color('primary')
                    ->requiresConfirmation()
                    ->modalHeading('Sync All Integrations')
                    ->modalDescription('This will queue a sync job for every active integration. Are you sure?')
                    ->action(function (): void {
                        $integrations = Integration::where('status', IntegrationStatus::Active->value)->get();
                        $count = 0;

                        foreach ($integrations as $integration) {
                            // Sync enough data to cover current + prior comparison period
                            $days = $integration->getComparisonPeriod() * 2;
                            TriggerIntegrationSync::dispatch($integration, $days);
                            $count++;
                        }

                        Notification::make()
                            ->title('All syncs queued')
                            ->body("{$count} integration sync(s) have been queued.")
                            ->success()
                            ->send();
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('sync')
                    ->label('Sync Now')
                    ->icon('heroicon-o-arrow-path')
                    ->color('primary')
                    ->action(function (Integration $record): void {
                        // Sync enough data to cover current + prior comparison period
                        $days = $record->getComparisonPeriod() * 2;
                        TriggerIntegrationSync::dispatch($record, $days);
                        Notification::make()
                            ->title('Sync queued')
                            ->body("Sync for {$record->integration_type?->label()} queued ({$days}-day window).")
                            ->success()
                            ->send();
                    }),
                Tables\Actions\EditAction::make(),
                Tables\Actions\DeleteAction::make(),
            ]);
    }

    public static function getCredentialsFormSchema(): Forms\Components\Section
    {
        return Forms\Components\Section::make('Credentials & Existing Data Synchronization')
            ->description('All credentials are stored encrypted at rest. Secret values are never sent back to the browser after saving; leave blank to keep existing secrets.')
            ->schema([
                Forms\Components\TextInput::make('shopify_access_token')
                    ->label('Access Token')
                    ->helperText('Custom App Access Token from your Shopify Partner dashboard.')
                    ->password()
                    ->placeholder(fn (?Integration $record): string => ! empty($record?->credentials_json['access_token']) ? 'Saved (encrypted) — enter new token to replace' : '')
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'shopify'),

                Forms\Components\TextInput::make('shopify_shop_domain')
                    ->label('Shop Domain')
                    ->helperText('e.g. your-store.myshopify.com')
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'shopify'),

                // ── Adobe Commerce: Existing Data Synchronization ──
                Forms\Components\Placeholder::make('adobe_sync_status_badge')
                    ->label('Existing Data Synchronization Status')
                    ->content(fn (?Integration $record): HtmlString => static::renderSyncStatusBadge($record))
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'adobe_commerce')
                    ->columnSpanFull(),

                Forms\Components\TextInput::make('adobe_base_url')
                    ->label('Store Base URL')
                    ->helperText('e.g. https://your-store.com (no trailing slash)')
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'adobe_commerce'),

                Forms\Components\TextInput::make('adobe_access_token')
                    ->label('Sync Integration Access Token')
                    ->helperText('Used by background commerce syncs only. Leave blank when editing to preserve the existing encrypted token.')
                    ->password()
                    ->placeholder(fn (?Integration $record): string => (! empty($record?->credentials_json['access_token']) || ! empty($record?->credentials_json['bearer_token'])) ? 'Saved (encrypted) — enter new token to replace' : 'Paste Magento sync integration token')
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'adobe_commerce'),

                Forms\Components\Fieldset::make('Legacy Admin Authentication (Fallback Only)')
                    ->schema([
                        Forms\Components\TextInput::make('adobe_admin_username')
                            ->label('Admin Username')
                            ->helperText('Magento admin user with REST API access (only if not using an Integration Access Token).'),

                        Forms\Components\TextInput::make('adobe_admin_password')
                            ->label('Admin Password')
                            ->password()
                            ->placeholder(fn (?Integration $record): string => ! empty($record?->credentials_json['admin_password']) ? 'Saved (encrypted) — leave blank to keep existing' : ''),
                    ])
                    ->visible(fn (Forms\Get $get): bool => $get('integration_type') === 'adobe_commerce')
                    ->columnSpanFull(),

                // Step 1: Property ID (always needed)
                Forms\Components\TextInput::make('ga4_property_id')
                    ->label('GA4 Property ID')
                    ->helperText('Found in GA4 → Admin → Property Details. e.g. 123456789')
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'ga4')
                    ->columnSpanFull(),

                // Step 2: Service Account JSON override (optional)
                Forms\Components\Textarea::make('ga4_service_account_json')
                    ->label('Service Account JSON (Optional Override)')
                    ->helperText('Paste Service Account JSON or Base64 string here if not configured globally via GA4_SERVICE_ACCOUNT_JSON in environment variables.')
                    ->rows(3)
                    ->live(onBlur: true)
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'ga4')
                    ->columnSpanFull(),

                // Step 3: Service Account / OAuth status display
                Forms\Components\Placeholder::make('ga4_auth_status')
                    ->label('Google Analytics Authentication')
                    ->content(function (?Integration $record, Forms\Get $get): \Illuminate\Support\HtmlString {
                        $formSa = $get('ga4_service_account_json');
                        $creds = $record?->credentials_json ?? [];
                        $saEmail = GA4Connector::getServiceAccountEmail($formSa ?: ($creds['service_account_json'] ?? null));
                        $hasOauth = ! empty($creds['refresh_token']);

                        if ($saEmail) {
                            $saHtml = '<div class="space-y-2 rounded-lg border border-green-200 bg-green-50 p-4">'
                                . '<div class="flex items-center gap-2">'
                                . '<span class="inline-flex items-center gap-1.5 rounded-full bg-green-200 px-2.5 py-0.5 text-xs font-semibold text-green-900">'
                                . '<svg class="h-3.5 w-3.5" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M16.707 5.293a1 1 0 010 1.414L8.414 15l-4.121-4.121a1 1 0 011.414-1.414L8.414 12.172l7.879-7.879a1 1 0 011.414 0z" clip-rule="evenodd"/></svg>'
                                . 'Service Account Active'
                                . '</span>'
                                . '<span class="text-xs text-green-900 font-mono font-medium">' . e($saEmail) . '</span>'
                                . '</div>'
                                . '<p class="text-xs text-green-800">'
                                . 'Add <strong>' . e($saEmail) . '</strong> as a <strong>Viewer</strong> in the client\'s Google Analytics property (<em>Admin &rarr; Property Access Management</em>). Background syncs will run automatically with zero token expirations.'
                                . '</p>'
                                . '</div>';

                            if ($hasOauth) {
                                $oauthEmail = $creds['authorized_email'] ?? 'Unknown';
                                $saHtml .= '<p class="mt-2 text-xs text-gray-500">Also linked to OAuth account: <strong>' . e($oauthEmail) . '</strong> (Service Account will be used primarily).</p>';
                            }

                            return new \Illuminate\Support\HtmlString($saHtml);
                        }

                        if ($hasOauth) {
                            $email = $creds['authorized_email'] ?? 'Unknown';
                            $date  = isset($creds['authorized_at'])
                                ? \Carbon\Carbon::parse($creds['authorized_at'])->diffForHumans()
                                : '';

                            return new \Illuminate\Support\HtmlString(
                                '<div class="flex items-center gap-3">'
                                . '<span class="inline-flex items-center gap-1.5 rounded-full bg-blue-100 px-3 py-1 text-sm font-medium text-blue-800">'
                                . 'OAuth Connected'
                                . '</span>'
                                . '<span class="text-sm text-gray-600">Authorized as <strong>' . e($email) . '</strong>' . ($date ? " &mdash; {$date}" : '') . '</span>'
                                . '</div>'
                            );
                        }

                        return new \Illuminate\Support\HtmlString(
                            '<div class="flex items-center gap-3">'
                            . '<span class="inline-flex items-center gap-1.5 rounded-full bg-amber-100 px-3 py-1 text-sm font-medium text-amber-800">'
                            . '<svg class="h-4 w-4" fill="currentColor" viewBox="0 0 20 20"><path fill-rule="evenodd" d="M8.257 3.099c.765-1.36 2.722-1.36 3.486 0l5.58 9.92c.75 1.334-.213 2.98-1.742 2.98H4.42c-1.53 0-2.493-1.646-1.743-2.98l5.58-9.92zM11 13a1 1 0 11-2 0 1 1 0 012 0zm-1-8a1 1 0 00-1 1v3a1 1 0 002 0V6a1 1 0 00-1-1z" clip-rule="evenodd"/></svg>'
                            . 'Not authorized'
                            . '</span>'
                            . '<span class="text-sm text-gray-500">Enter a Property ID above to use the Service Account, or authorize via OAuth below.</span>'
                            . '</div>'
                        );
                    })
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'ga4')
                    ->columnSpanFull(),

                // Step 3: OAuth Actions (shown if manual OAuth is needed or active)
                Forms\Components\Actions::make([
                    Forms\Components\Actions\Action::make('authorize_google')
                        ->label('Authorize via OAuth')
                        ->icon('heroicon-o-arrow-top-right-on-square')
                        ->color('gray')
                        ->action(function (?Integration $record, Forms\Get $get, $livewire) {
                            if (! $record) return null;
                            $propertyId = $get('ga4_property_id');
                            if ($propertyId) {
                                $creds = $record->credentials_json ?? [];
                                $creds['property_id'] = trim((string) $propertyId);
                                $creds['auth_method'] = 'oauth2_user';
                                $record->update(['credentials_json' => $creds]);
                            }
                            if (method_exists($livewire, 'save')) {
                                $livewire->save(shouldRedirect: false);
                            }
                            return redirect()->away(route('google.oauth.redirect', [
                                'integration' => $record->id,
                                'property_id' => $propertyId,
                            ]));
                        })
                        ->visible(fn (?Integration $record, Forms\Get $get) =>
                            $get('integration_type') === 'ga4'
                            && $record !== null
                            && empty($record->credentials_json['refresh_token'])
                        ),

                    Forms\Components\Actions\Action::make('disconnect_google')
                        ->label('Disconnect OAuth')
                        ->icon('heroicon-o-x-circle')
                        ->color('danger')
                        ->requiresConfirmation()
                        ->modalHeading('Disconnect OAuth Token')
                        ->modalDescription('This will revoke the OAuth token. If a Service Account is configured, background syncs will continue via Service Account.')
                        ->url(fn (?Integration $record) => $record
                            ? route('google.oauth.revoke', $record)
                            : null
                        )
                        ->visible(fn (?Integration $record, Forms\Get $get) =>
                            $get('integration_type') === 'ga4'
                            && $record !== null
                            && ! empty($record->credentials_json['refresh_token'])
                        ),
                ])
                ->visible(fn (Forms\Get $get) => $get('integration_type') === 'ga4')
                ->columnSpanFull(),

                // ── Clarity ───────────────────────────────────────────────
                Forms\Components\TextInput::make('clarity_bearer_token')
                    ->label('Bearer Token')
                    ->helperText('Generated from Clarity project settings → API access.')
                    ->password()
                    ->revealable()
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'clarity'),

                Forms\Components\TextInput::make('clarity_project_id')
                    ->label('Clarity Project ID')
                    ->helperText('Found in your Clarity project URL.')
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'clarity'),

                // ── New Relic ─────────────────────────────────────────────
                Forms\Components\TextInput::make('newrelic_api_key')
                    ->label('API Key')
                    ->helperText('New Relic User API key. Found in New Relic → API Keys → User type.')
                    ->password()
                    ->revealable()
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'new_relic'),

                Forms\Components\TextInput::make('newrelic_application_id')
                    ->label('Application ID')
                    ->helperText('Found in New Relic → APM → your app → Settings. The numeric ID in the URL.')
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'new_relic'),

                // ── Klaviyo ───────────────────────────────────────────────
                Forms\Components\TextInput::make('klaviyo_api_key')
                    ->label('Private API Key')
                    ->helperText('Found in Klaviyo → Settings → API Keys. Use a Private API key (starts with "pk_").')
                    ->password()
                    ->revealable()
                    ->visible(fn (Forms\Get $get) => $get('integration_type') === 'klaviyo'),

                // ── Raw JSON (hidden for GA4, New Relic, Klaviyo & Adobe Commerce — secrets redacted from browser) ──
                Forms\Components\Textarea::make('credentials_json')
                    ->label('Raw Credentials JSON (Advanced)')
                    ->helperText('Stored encrypted at rest. For GA4 use the Authorize button above.')
                    ->rows(3)
                    ->columnSpanFull()
                    ->hidden(fn (Forms\Get $get) => in_array($get('integration_type'), ['ga4', 'new_relic', 'klaviyo', 'adobe_commerce']))
                    ->dehydrateStateUsing(function ($state) {
                        if (is_array($state)) {
                            return $state;
                        }
                        if (is_string($state) && str_starts_with(trim((string) $state), '{')) {
                            $decoded = json_decode($state, true);
                            return is_array($decoded) ? $decoded : null;
                        }
                        return null;
                    }),
            ]);
    }

    public static function getAdobeCommerceReadMcpSection(): Forms\Components\Section
    {
        return Forms\Components\Section::make('Adobe Commerce — MCP Read-Only Access')
            ->description('Least-privilege Magento credentials used solely for GET catalog, attribute, category, store-view, and stock reads via MCP.')
            ->schema([
                Forms\Components\Placeholder::make('adobe_mcp_read_status_badge')
                    ->label('MCP Read Credential Verification')
                    ->content(fn (?Integration $record): HtmlString => static::renderMcpVerificationBadge($record, 'read'))
                    ->columnSpanFull(),

                Forms\Components\Select::make('adobe_mcp_auth_mode')
                    ->label('Read Authentication Method')
                    ->options([
                        'bearer' => 'Bearer Integration Token (Default)',
                        'oauth1' => 'Advanced: OAuth 1.0a (HMAC-SHA256)',
                    ])
                    ->default('bearer')
                    ->live()
                    ->helperText('Use OAuth 1.0a only if Magento disables standalone Integration Bearer tokens.'),

                Forms\Components\TextInput::make('adobe_mcp_access_token')
                    ->label('Dedicated MCP Read Access Token')
                    ->password()
                    ->placeholder(fn (?Integration $record): string => ! empty($record?->credentials_json['mcp_access_token']) ? 'Saved (encrypted) — leave blank to keep existing' : 'Paste Magento MCP read-only token')
                    ->helperText('Must exclude Orders, Customers PII, and write ACLs.'),

                Forms\Components\Fieldset::make('Advanced OAuth 1.0a Credentials (MCP Read)')
                    ->schema([
                        Forms\Components\TextInput::make('adobe_mcp_consumer_key')
                            ->label('Consumer Key')
                            ->password()
                            ->placeholder(fn (?Integration $record): string => ! empty($record?->credentials_json['mcp_consumer_key']) ? 'Saved (encrypted) — leave blank to keep' : ''),

                        Forms\Components\TextInput::make('adobe_mcp_consumer_secret')
                            ->label('Consumer Secret')
                            ->password()
                            ->placeholder(fn (?Integration $record): string => ! empty($record?->credentials_json['mcp_consumer_secret']) ? 'Saved (encrypted) — leave blank to keep' : ''),

                        Forms\Components\TextInput::make('adobe_mcp_access_token_secret')
                            ->label('Access Token Secret')
                            ->password()
                            ->placeholder(fn (?Integration $record): string => ! empty($record?->credentials_json['mcp_access_token_secret']) ? 'Saved (encrypted) — leave blank to keep' : ''),
                    ])
                    ->visible(fn (Forms\Get $get): bool => $get('adobe_mcp_auth_mode') === 'oauth1')
                    ->columns(3)
                    ->columnSpanFull(),
            ])
            ->visible(fn (Forms\Get $get): bool => $get('integration_type') === 'adobe_commerce')
            ->collapsible();
    }

    public static function getAdobeCommerceWriteMcpSection(): Forms\Components\Section
    {
        return Forms\Components\Section::make('Adobe Commerce — MCP Controlled Write Access')
            ->description('Dedicated write credentials kept strictly separate from Sync and Read tokens. Live writes remain blocked unless Forge write kill switches are enabled.')
            ->schema([
                Forms\Components\Placeholder::make('adobe_mcp_write_status_badge')
                    ->label('MCP Write Credential & Governance Status')
                    ->content(fn (?Integration $record): HtmlString => static::renderMcpVerificationBadge($record, 'write'))
                    ->columnSpanFull(),

                Forms\Components\Select::make('adobe_mcp_write_auth_mode')
                    ->label('Write Authentication Method')
                    ->options([
                        'bearer' => 'Bearer Integration Token (Default)',
                        'oauth1' => 'Advanced: OAuth 1.0a (HMAC-SHA256)',
                    ])
                    ->default('bearer')
                    ->live(),

                Forms\Components\TextInput::make('adobe_mcp_write_access_token')
                    ->label('Dedicated MCP Content Write Token')
                    ->password()
                    ->placeholder(fn (?Integration $record): string => ! empty($record?->credentials_json['mcp_write_access_token']) ? 'Saved (encrypted) — leave blank to keep existing' : 'Paste Magento MCP write token')
                    ->helperText('Strictly scoped to Product Content PUT updates (no Orders, Customers PII, Pricing, or Delete ACLs).'),

                Forms\Components\Fieldset::make('Advanced OAuth 1.0a Credentials (MCP Write)')
                    ->schema([
                        Forms\Components\TextInput::make('adobe_mcp_write_consumer_key')
                            ->label('Write Consumer Key')
                            ->password()
                            ->placeholder(fn (?Integration $record): string => ! empty($record?->credentials_json['mcp_write_consumer_key']) ? 'Saved (encrypted) — leave blank to keep' : ''),

                        Forms\Components\TextInput::make('adobe_mcp_write_consumer_secret')
                            ->label('Write Consumer Secret')
                            ->password()
                            ->placeholder(fn (?Integration $record): string => ! empty($record?->credentials_json['mcp_write_consumer_secret']) ? 'Saved (encrypted) — leave blank to keep' : ''),

                        Forms\Components\TextInput::make('adobe_mcp_write_access_token_secret')
                            ->label('Write Access Token Secret')
                            ->password()
                            ->placeholder(fn (?Integration $record): string => ! empty($record?->credentials_json['mcp_write_access_token_secret']) ? 'Saved (encrypted) — leave blank to keep' : ''),
                    ])
                    ->visible(fn (Forms\Get $get): bool => $get('adobe_mcp_write_auth_mode') === 'oauth1')
                    ->columns(3)
                    ->columnSpanFull(),
            ])
            ->visible(fn (Forms\Get $get): bool => $get('integration_type') === 'adobe_commerce')
            ->collapsible()
            ->collapsed();
    }

    public static function renderSyncStatusBadge(?Integration $record): HtmlString
    {
        if (! $record) {
            return new HtmlString('<span class="text-xs text-gray-500">Save the integration to verify connectivity and sync health.</span>');
        }

        $creds = is_array($record->credentials_json) ? $record->credentials_json : [];
        $hasSyncToken = ! empty($creds['access_token']) || ! empty($creds['bearer_token']) || (! empty($creds['admin_username']) && ! empty($creds['admin_password']));
        $statusLabel = $record->status instanceof IntegrationStatus ? $record->status->label() : (string) $record->status;
        $lastSync = $record->last_sync_at ? $record->last_sync_at->diffForHumans() . ' (' . $record->last_sync_at->toDateTimeString() . ')' : 'Never';
        $badgeClass = $hasSyncToken ? 'bg-green-100 text-green-800' : 'bg-amber-100 text-amber-800';
        $tokenText = $hasSyncToken ? 'Configured (Encrypted)' : 'Not Configured';

        return new HtmlString(
            '<div class="flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3 text-xs dark:border-gray-700 dark:bg-gray-800">'
            . '<span class="inline-flex items-center rounded-full px-2.5 py-0.5 font-semibold ' . $badgeClass . '">' . e($tokenText) . '</span>'
            . '<span><strong>Integration Status:</strong> ' . e($statusLabel) . '</span>'
            . '<span><strong>Last Sync:</strong> ' . e($lastSync) . '</span>'
            . '</div>'
        );
    }

    public static function renderMcpVerificationBadge(?Integration $record, string $mode): HtmlString
    {
        if (! $record) {
            return new HtmlString('<span class="text-xs text-gray-500">Not configured yet.</span>');
        }

        $creds = is_array($record->credentials_json) ? $record->credentials_json : [];
        $hasCreds = $mode === 'write'
            ? ! empty($creds['mcp_write_access_token'])
            : ! empty($creds['mcp_access_token']);
        $hasOAuth = $mode === 'write'
            ? (! empty($creds['mcp_write_consumer_key']) && ! empty($creds['mcp_write_consumer_secret']) && ! empty($creds['mcp_write_access_token_secret']))
            : (! empty($creds['mcp_consumer_key']) && ! empty($creds['mcp_consumer_secret']) && ! empty($creds['mcp_access_token_secret']));

        $latestAudit = null;
        if (Schema::hasTable('mcp_audit_logs')) {
            $latestAudit = McpAuditLog::query()
                ->where('client_id', $record->client_id)
                ->where('event_type', 'mcp_credential_verification')
                ->orderByDesc('id')
                ->limit(15)
                ->get(['status', 'redacted_params_json', 'created_at'])
                ->first(static fn (McpAuditLog $log): bool => ($log->redacted_params_json['mode'] ?? 'read') === $mode);
        }

        $configuredBadge = $hasCreds
            ? '<span class="inline-flex items-center rounded-full bg-green-100 px-2.5 py-0.5 font-semibold text-green-800">Configured (' . ($hasOAuth ? 'OAuth 1.0a' : 'Bearer') . ')</span>'
            : '<span class="inline-flex items-center rounded-full bg-gray-100 px-2.5 py-0.5 font-semibold text-gray-700">Not Configured</span>';

        $verifyHtml = '<span class="text-gray-500">No verification run recorded yet.</span>';
        if ($latestAudit instanceof McpAuditLog) {
            $p = is_array($latestAudit->redacted_params_json) ? $latestAudit->redacted_params_json : [];
            $compliant = (bool) ($p['least_privilege_compliant'] ?? false);
            $verifiedAt = $latestAudit->created_at?->toDateTimeString() ?? '';
            $verifyHtml = $compliant
                ? '<span class="text-green-700 font-medium">Least-Privilege Verified (' . e($verifiedAt) . ')</span>'
                : '<span class="text-amber-700 font-medium">Check Warning / Non-Compliant (' . e($verifiedAt) . ')</span>';
        }

        $writeNote = '';
        if ($mode === 'write') {
            $writesOn = $record->client?->isMcpWritesEnabled() ?? false;
            $writeNote = '<span><strong>Write Switch:</strong> ' . ($writesOn ? '<span class="text-amber-700 font-semibold">Enabled</span>' : '<span class="text-gray-700">Disabled (Safe Default)</span>') . '</span>';
        }

        return new HtmlString(
            '<div class="flex flex-wrap items-center gap-3 rounded-lg border border-gray-200 bg-gray-50 p-3 text-xs dark:border-gray-700 dark:bg-gray-800">'
            . $configuredBadge
            . '<span><strong>Last Check:</strong> ' . $verifyHtml . '</span>'
            . $writeNote
            . '</div>'
        );
    }

    public static function serializeCredentials(array $data, ?array $existing = []): array
    {
        $integrationType = $data['integration_type'] ?? null;
        if ($integrationType instanceof \App\Enums\IntegrationType) {
            $integrationType = $integrationType->value;
        }
        $existing = $existing ?? [];

        if ($integrationType === 'ga4') {
            $propertyId = trim((string) ($data['ga4_property_id'] ?? ''));
            $saJsonRaw = trim((string) ($data['ga4_service_account_json'] ?? ''));

            $mergedCreds = $existing;
            if ($saJsonRaw !== '') {
                $mergedCreds['service_account_json'] = $saJsonRaw;
            }

            if ($propertyId !== '') {
                $saEmail = GA4Connector::getServiceAccountEmail($mergedCreds['service_account_json'] ?? null);
                $hasOauth = ! empty($mergedCreds['refresh_token']);
                $authMethod = $mergedCreds['auth_method'] ?? ($saEmail ? 'service_account' : ($hasOauth ? 'oauth2_user' : 'service_account'));

                $data['credentials_json'] = array_merge($mergedCreds, [
                    'property_id' => $propertyId,
                    'auth_method' => $authMethod,
                ]);

                if ($saEmail && (! isset($data['status']) || $data['status'] === IntegrationStatus::Pending->value || $data['status'] === IntegrationStatus::Pending)) {
                    $data['status'] = IntegrationStatus::Active->value;
                }
            } else {
                $data['credentials_json'] = $mergedCreds;
            }
        }

        $nonEmpty = static fn (array $fields): array => array_filter(
            $fields,
            static fn (mixed $v): bool => $v !== null && trim((string) $v) !== '',
        );

        if ($integrationType === 'clarity') {
            $data['credentials_json'] = array_merge($existing, $nonEmpty([
                'bearer_token' => $data['clarity_bearer_token'] ?? null,
                'project_id'   => $data['clarity_project_id'] ?? null,
            ]));
        }

        if ($integrationType === 'shopify') {
            $data['credentials_json'] = array_merge($existing, $nonEmpty([
                'access_token' => $data['shopify_access_token'] ?? null,
                'shop_domain'  => $data['shopify_shop_domain'] ?? null,
            ]));
        }

        if ($integrationType === 'adobe_commerce') {
            $data['credentials_json'] = array_merge($existing, $nonEmpty([
                'base_url'                      => $data['adobe_base_url'] ?? null,
                'access_token'                  => $data['adobe_access_token'] ?? null,
                'mcp_access_token'              => $data['adobe_mcp_access_token'] ?? null,
                'mcp_consumer_key'              => $data['adobe_mcp_consumer_key'] ?? null,
                'mcp_consumer_secret'           => $data['adobe_mcp_consumer_secret'] ?? null,
                'mcp_access_token_secret'       => $data['adobe_mcp_access_token_secret'] ?? null,
                'mcp_write_access_token'        => $data['adobe_mcp_write_access_token'] ?? null,
                'mcp_write_consumer_key'        => $data['adobe_mcp_write_consumer_key'] ?? null,
                'mcp_write_consumer_secret'     => $data['adobe_mcp_write_consumer_secret'] ?? null,
                'mcp_write_access_token_secret' => $data['adobe_mcp_write_access_token_secret'] ?? null,
                'admin_username'                => $data['adobe_admin_username'] ?? null,
                'admin_password'                => $data['adobe_admin_password'] ?? null,
            ]));
        }

        if ($integrationType === 'new_relic') {
            $data['credentials_json'] = array_merge($existing, $nonEmpty([
                'api_key'        => $data['newrelic_api_key'] ?? null,
                'application_id' => $data['newrelic_application_id'] ?? null,
            ]));
        }

        if ($integrationType === 'klaviyo') {
            $data['credentials_json'] = array_merge($existing, $nonEmpty([
                'api_key' => $data['klaviyo_api_key'] ?? null,
            ]));
        }

        // Remove virtual fields that don't map to DB columns
        unset(
            $data['ga4_property_id'],
            $data['ga4_service_account_json'],
            $data['shopify_access_token'],
            $data['shopify_shop_domain'],
            $data['adobe_access_token'],
            $data['adobe_mcp_auth_mode'],
            $data['adobe_mcp_access_token'],
            $data['adobe_mcp_consumer_key'],
            $data['adobe_mcp_consumer_secret'],
            $data['adobe_mcp_access_token_secret'],
            $data['adobe_mcp_write_auth_mode'],
            $data['adobe_mcp_write_access_token'],
            $data['adobe_mcp_write_consumer_key'],
            $data['adobe_mcp_write_consumer_secret'],
            $data['adobe_mcp_write_access_token_secret'],
            $data['adobe_bearer_token'],
            $data['adobe_base_url'],
            $data['adobe_admin_username'],
            $data['adobe_admin_password'],
            $data['clarity_bearer_token'],
            $data['clarity_project_id'],
            $data['newrelic_api_key'],
            $data['newrelic_application_id'],
            $data['klaviyo_api_key'],
        );

        return $data;
    }

    public static function deserializeCredentials(array $data, ?array $credentials = [], bool $redactSecretsForBrowser = false): array
    {
        $credentials = $credentials ?? [];
        $type = $data['integration_type'] ?? null;
        if ($type instanceof \App\Enums\IntegrationType) {
            $type = $type->value;
        }

        if ($type === 'ga4') {
            $data['ga4_property_id'] = $credentials['property_id'] ?? null;
            $data['ga4_service_account_json'] = $redactSecretsForBrowser
                ? null
                : (is_array($credentials['service_account_json'] ?? null)
                    ? json_encode($credentials['service_account_json'])
                    : ($credentials['service_account_json'] ?? null));
        }

        if ($type === 'clarity') {
            $data['clarity_bearer_token'] = $redactSecretsForBrowser ? null : ($credentials['bearer_token'] ?? null);
            $data['clarity_project_id']   = $credentials['project_id'] ?? null;
        }

        if ($type === 'shopify') {
            $data['shopify_access_token'] = $redactSecretsForBrowser ? null : ($credentials['access_token'] ?? null);
            $data['shopify_shop_domain']  = $credentials['shop_domain'] ?? null;
        }

        if ($type === 'adobe_commerce') {
            $hasReadOAuth = ! empty($credentials['mcp_consumer_key'])
                || ! empty($credentials['mcp_consumer_secret'])
                || ! empty($credentials['mcp_access_token_secret']);
            $hasWriteOAuth = ! empty($credentials['mcp_write_consumer_key'])
                || ! empty($credentials['mcp_write_consumer_secret'])
                || ! empty($credentials['mcp_write_access_token_secret']);

            $data['adobe_base_url']                = $credentials['base_url'] ?? null;
            $data['adobe_admin_username']          = $credentials['admin_username'] ?? null;
            $data['adobe_mcp_auth_mode']           = $hasReadOAuth ? 'oauth1' : 'bearer';
            $data['adobe_mcp_write_auth_mode']     = $hasWriteOAuth ? 'oauth1' : 'bearer';

            if ($redactSecretsForBrowser) {
                $data['adobe_access_token']                  = null;
                $data['adobe_mcp_access_token']              = null;
                $data['adobe_mcp_consumer_key']              = null;
                $data['adobe_mcp_consumer_secret']           = null;
                $data['adobe_mcp_access_token_secret']       = null;
                $data['adobe_mcp_write_access_token']        = null;
                $data['adobe_mcp_write_consumer_key']        = null;
                $data['adobe_mcp_write_consumer_secret']     = null;
                $data['adobe_mcp_write_access_token_secret'] = null;
                $data['adobe_admin_password']                = null;
            } else {
                $data['adobe_access_token']                  = $credentials['access_token'] ?? $credentials['bearer_token'] ?? null;
                $data['adobe_mcp_access_token']              = $credentials['mcp_access_token'] ?? null;
                $data['adobe_mcp_consumer_key']              = $credentials['mcp_consumer_key'] ?? null;
                $data['adobe_mcp_consumer_secret']           = $credentials['mcp_consumer_secret'] ?? null;
                $data['adobe_mcp_access_token_secret']       = $credentials['mcp_access_token_secret'] ?? null;
                $data['adobe_mcp_write_access_token']        = $credentials['mcp_write_access_token'] ?? null;
                $data['adobe_mcp_write_consumer_key']        = $credentials['mcp_write_consumer_key'] ?? null;
                $data['adobe_mcp_write_consumer_secret']     = $credentials['mcp_write_consumer_secret'] ?? null;
                $data['adobe_mcp_write_access_token_secret'] = $credentials['mcp_write_access_token_secret'] ?? null;
                $data['adobe_admin_password']                = $credentials['admin_password'] ?? null;
            }
        }

        if ($type === 'new_relic') {
            $data['newrelic_api_key']        = $redactSecretsForBrowser ? null : ($credentials['api_key'] ?? null);
            $data['newrelic_application_id'] = $credentials['application_id'] ?? null;
        }

        if ($type === 'klaviyo') {
            $data['klaviyo_api_key'] = $redactSecretsForBrowser ? null : ($credentials['api_key'] ?? null);
        }

        $data['credentials_json'] = (! $redactSecretsForBrowser && ! empty($credentials))
            ? json_encode($credentials, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            : null;

        return $data;
    }

    public static function getRelations(): array
    {
        return [
            RelationManagers\SyncLogsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index'  => Pages\ListIntegrations::route('/'),
            'create' => Pages\CreateIntegration::route('/create'),
            'edit'   => Pages\EditIntegration::route('/{record}/edit'),
        ];
    }
}
