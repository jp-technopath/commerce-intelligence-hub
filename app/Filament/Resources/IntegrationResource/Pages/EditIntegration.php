<?php

namespace App\Filament\Resources\IntegrationResource\Pages;

use App\Enums\IntegrationType;
use App\Filament\Resources\IntegrationResource;
use App\Services\Connectors\AdobeCommerceConnector;
use App\Services\Connectors\ClarityConnector;
use App\Services\Connectors\GA4Connector;
use App\Services\Connectors\KlaviyoConnector;
use App\Services\Connectors\Magento\MagentoCredentialCapabilityVerifier;
use App\Services\Connectors\NewRelicConnector;
use App\Services\Connectors\ShopifyConnector;
use App\Services\Mcp\McpUsageTracker;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Str;

class EditIntegration extends EditRecord
{
    protected static string $resource = IntegrationResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('test_connection')
                ->label('Test Connection')
                ->icon('heroicon-o-signal')
                ->color('gray')
                ->visible(fn () => in_array(
                    $this->record->integration_type,
                    [IntegrationType::GA4, IntegrationType::Clarity, IntegrationType::AdobeCommerce, IntegrationType::NewRelic, IntegrationType::Klaviyo, IntegrationType::Shopify]
                ))
                ->action(function (): void {
                    // Save form changes first so credentials on record in DB are updated with user inputs
                    $this->save(shouldRedirect: false);

                    $type = $this->record->integration_type;

                    $result = match ($type) {
                        IntegrationType::GA4           => (new GA4Connector($this->record))->testConnection(),
                        IntegrationType::Clarity       => (new ClarityConnector($this->record))->testConnection(),
                        IntegrationType::AdobeCommerce => (new AdobeCommerceConnector($this->record))->testConnection(),
                        IntegrationType::NewRelic      => (new NewRelicConnector($this->record))->testConnection(),
                        IntegrationType::Klaviyo       => (new KlaviyoConnector($this->record))->testConnection(),
                        IntegrationType::Shopify       => (new ShopifyConnector($this->record))->testConnection(),
                        default                        => ['success' => false, 'message' => 'Test not available for this integration type.'],
                    };

                    if ($result['success']) {
                        Notification::make()->title('Connection successful')->body($result['message'])->success()->send();
                    } else {
                        Notification::make()->title('Connection failed')->body($result['message'])->danger()->send();
                    }
                }),

            Actions\Action::make('verify_mcp_read_credentials')
                ->label('Verify MCP Read')
                ->icon('heroicon-o-shield-check')
                ->color('info')
                ->visible(fn (): bool => $this->record->integration_type === IntegrationType::AdobeCommerce && (auth()->user()?->isInternalStaff() ?? false))
                ->action(fn () => $this->runMcpCredentialCheck('read')),

            Actions\Action::make('verify_mcp_write_credentials')
                ->label('Verify MCP Write')
                ->icon('heroicon-o-lock-closed')
                ->color('warning')
                ->visible(fn (): bool => $this->record->integration_type === IntegrationType::AdobeCommerce && (auth()->user()?->isInternalStaff() ?? false))
                ->action(fn () => $this->runMcpCredentialCheck('write')),

            Actions\DeleteAction::make(),
        ];
    }

    protected function runMcpCredentialCheck(string $mode): void
    {
        $this->save(shouldRedirect: false);
        $client = $this->record->client;
        if (! $client) {
            Notification::make()->title('No customer bound')->danger()->send();

            return;
        }

        try {
            $res = (new MagentoCredentialCapabilityVerifier())->verify($this->record, $client, $mode);
            app(McpUsageTracker::class)->recordAuditEvent(
                eventType: 'mcp_credential_verification',
                status: ($res['least_privilege_compliant'] ?? false) ? 'success' : 'error',
                httpStatus: 200,
                client: $client,
                user: auth()->user(),
                params: $res,
                correlationId: (string) Str::uuid(),
            );

            if (! empty($res['least_privilege_compliant'])) {
                Notification::make()
                    ->title('MCP ' . ucfirst($mode) . ' Credentials Verified')
                    ->body('Auth scheme: ' . ($res['auth_scheme_used'] ?? 'unknown') . ' | Least-privilege compliant.')
                    ->success()
                    ->send();
            } else {
                Notification::make()
                    ->title('MCP ' . ucfirst($mode) . ' Check Warning')
                    ->body('Compliance check reported blockers or overprivileged scopes; see MCP audit log.')
                    ->warning()
                    ->persistent()
                    ->send();
            }
        } catch (\Throwable $e) {
            Notification::make()
                ->title('MCP ' . ucfirst($mode) . ' Verification Failed')
                ->body($e->getMessage())
                ->danger()
                ->persistent()
                ->send();
        }
    }

    protected ?array $beforeMonitoringConfigSnapshot = null;

    /**
     * When saving, merge virtual credential fields into credentials_json and preserve monitoring_config keys.
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = IntegrationResource::serializeCredentials($data, $this->record->credentials_json ?? []);

        $manager = new \App\Services\Configuration\ClientConfigurationManager();
        $existing = is_array($this->record->monitoring_config) ? $this->record->monitoring_config : [];
        $this->beforeMonitoringConfigSnapshot = $existing;
        $submitted = is_array($data['monitoring_config'] ?? null) ? $data['monitoring_config'] : [];

        $data['monitoring_config'] = $manager->mergeFormSubmission(
            $existing,
            $submitted,
            \App\Services\Configuration\ClientConfigurationManager::PROTECTED_INTEGRATION_KEYS
        );

        return $data;
    }

    protected function afterSave(): void
    {
        if ($this->beforeMonitoringConfigSnapshot === null) {
            return;
        }

        $manager = new \App\Services\Configuration\ClientConfigurationManager();
        $after = is_array($this->record->monitoring_config) ? $this->record->monitoring_config : [];
        $changed = $manager->computeChangedKeys($this->beforeMonitoringConfigSnapshot, $after);

        if (! empty($changed)) {
            $manager->recordAudit(
                clientId: $this->record->client_id,
                integrationId: $this->record->id,
                actorUserId: auth()->id(),
                configScope: 'integration.monitoring_config',
                version: (int) ($after['_meta']['version'] ?? 1),
                changedKeys: $changed,
                before: $this->beforeMonitoringConfigSnapshot,
                after: $after,
                source: 'filament_ui',
                ipAddress: request()?->ip()
            );
        }
    }

    /**
     * Pre-fill non-secret fields from credentials_json when loading the browser form.
     * Raw tokens/passwords are redacted to null so secrets are never exposed in DOM/snapshots.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        return IntegrationResource::deserializeCredentials($data, $this->record->credentials_json ?? [], redactSecretsForBrowser: true);
    }
}

