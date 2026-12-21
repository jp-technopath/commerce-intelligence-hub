<?php

namespace App\Filament\Resources\ClientResource\Pages;

use App\Filament\Resources\ClientResource;
use App\Models\ClientFindingConfiguration;
use App\Services\Intelligence\FindingConfigurationService;
use App\Services\Intelligence\FindingConfigurationValidator;
use App\Services\Intelligence\FindingRulePreviewer;
use Filament\Actions;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Storage;

class EditClient extends EditRecord
{
    protected static string $resource = ClientResource::class;

    protected function getHeaderActions(): array
    {
        $client = $this->getRecord();

        return [
            Actions\ActionGroup::make([
                // 1. Download JSON Template
                Actions\Action::make('download_rules_template')
                    ->label('Download Rules Template (JSON)')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->action(function () use ($client) {
                        $service = new FindingConfigurationService();
                        $template = $service->generateTemplate($client);
                        $filename = "finding-rules-client-{$client->id}.json";

                        return response()->streamDownload(function () use ($template) {
                            echo json_encode($template, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                        }, $filename, ['Content-Type' => 'application/json']);
                    }),

                // 2. Download JSON Schema
                Actions\Action::make('download_rules_schema')
                    ->label('Download JSON Schema')
                    ->icon('heroicon-o-document-text')
                    ->action(function () use ($client) {
                        $service = new FindingConfigurationService();
                        $schema = $service->generateJsonSchema($client);
                        $filename = "finding-rules-schema-client-{$client->id}.json";

                        return response()->streamDownload(function () use ($schema) {
                            echo json_encode($schema, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                        }, $filename, ['Content-Type' => 'application/json']);
                    }),

                // 3. Download Full Package (ZIP)
                Actions\Action::make('download_rules_package')
                    ->label('Download Package (ZIP)')
                    ->icon('heroicon-o-archive-box')
                    ->action(function () use ($client) {
                        $service = new FindingConfigurationService();
                        $zipPath = $service->generateDownloadZip($client);
                        $filename = "finding-rules-package-client-{$client->id}.zip";

                        return response()->download($zipPath, $filename)->deleteFileAfterSend(true);
                    }),

                // 4. Upload & Validate
                Actions\Action::make('upload_findings_config')
                    ->label('Upload Findings Configuration')
                    ->icon('heroicon-o-arrow-up-tray')
                    ->color('primary')
                    ->modalHeading('Upload Findings Configuration')
                    ->modalDescription('Upload your customized JSON configuration. The system will strictly validate metrics, operators, and quality gates before allowing activation.')
                    ->modalSubmitActionLabel('Validate & Save')
                    ->form([
                        Forms\Components\FileUpload::make('config_file')
                            ->label('Upload JSON File')
                            ->acceptedFileTypes(['application/json', 'text/json', 'text/plain'])
                            ->disk('local')
                            ->directory('temp-uploads'),

                        Forms\Components\Textarea::make('config_json')
                            ->label('Or Paste Configuration JSON')
                            ->rows(8)
                            ->placeholder('{"schema_version": "1.0", "client": {"id": ' . $client->id . ' ...'),

                        Forms\Components\Toggle::make('activate_now')
                            ->label('Activate immediately if valid')
                            ->default(true)
                            ->helperText('If checked, this version becomes active immediately. If unchecked, saved as draft.'),
                    ])
                    ->action(function (array $data) use ($client): void {
                        $rawJson = null;

                        if (! empty($data['config_file'])) {
                            $filePath = Storage::disk('local')->path($data['config_file']);
                            if (file_exists($filePath)) {
                                $rawJson = file_get_contents($filePath);
                                @unlink($filePath);
                            }
                        }

                        if (empty($rawJson) && ! empty($data['config_json'])) {
                            $rawJson = trim($data['config_json']);
                        }

                        if (empty($rawJson)) {
                            Notification::make()
                                ->title('No Configuration Provided')
                                ->body('Please either upload a JSON file or paste JSON content.')
                                ->danger()
                                ->send();
                            return;
                        }

                        $validator = new FindingConfigurationValidator();
                        $res = $validator->validate($client, $rawJson);

                        if (! $res['is_valid']) {
                            Notification::make()
                                ->title('Configuration Validation Failed')
                                ->body(implode("\n", $res['errors']))
                                ->danger()
                                ->persistent()
                                ->send();
                            return;
                        }

                        $nextVersion = ClientFindingConfiguration::nextVersionForClient($client->id);
                        $activate = ! empty($data['activate_now']);

                        $configRecord = ClientFindingConfiguration::create([
                            'client_id'          => $client->id,
                            'version'            => $nextVersion,
                            'configuration_json' => $res['validated_data'],
                            'rules_count'        => count($res['validated_data']['rules']),
                            'status'             => $activate ? ClientFindingConfiguration::STATUS_ACTIVE : ClientFindingConfiguration::STATUS_DRAFT,
                            'created_by'         => auth()->id(),
                            'activated_at'       => $activate ? now() : null,
                        ]);

                        if ($activate) {
                            $configRecord->activate();
                        }

                        $previewer = new FindingRulePreviewer();
                        $previewMarkdown = $previewer->toMarkdown($res['validated_data']);

                        Notification::make()
                            ->title($activate ? "Configuration v{$nextVersion} Activated" : "Configuration v{$nextVersion} Saved (Draft)")
                            ->body("Validated " . count($res['validated_data']['rules']) . " rule(s) successfully.\n\n" . substr($previewMarkdown, 0, 300) . "...")
                            ->success()
                            ->persistent()
                            ->send();
                    }),

                // 5. View Active Rules & Preview
                Actions\Action::make('view_active_config')
                    ->label('View Active Rules')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading("Active Finding Rules for {$client->name}")
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(function () use ($client) {
                        $active = ClientFindingConfiguration::where('client_id', $client->id)->active()->first();
                        $previewer = new FindingRulePreviewer();
                        $preview = $active ? $previewer->generatePreview($active->configuration_json) : [];
                        $detectorStatuses = app(\App\Services\Intelligence\DetectorExecutionTracker::class)->getClientDetectorStatusSummary($client);

                        return view('filament.components.finding-rules-preview', [
                            'preview'          => $preview,
                            'config'           => $active,
                            'detectorStatuses' => $detectorStatuses,
                        ]);
                    }),

                // 6. Version History & Rollback
                Actions\Action::make('version_history')
                    ->label('Version History & Rollback')
                    ->icon('heroicon-o-clock')
                    ->color('gray')
                    ->modalHeading("Finding Rules Version History — {$client->name}")
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close')
                    ->modalContent(function () use ($client) {
                        $versions = ClientFindingConfiguration::where('client_id', $client->id)
                            ->orderBy('version', 'desc')
                            ->get();

                        return view('filament.components.finding-rules-history', [
                            'versions' => $versions,
                            'client'   => $client,
                        ]);
                    }),
            ])
            ->label('Findings Rules')
            ->icon('heroicon-o-cog-6-tooth')
            ->button(),

            Actions\ActionGroup::make([
                Actions\Action::make('download_mcp_config_template')
                    ->label('Download Neutral MCP Config Template (JSON)')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->action(function () use ($client) {
                        $template = (new \App\Services\Mcp\Rules\McpCatalogRuleValidator())->neutralTemplate();
                        $filename = "mcp-rules-template-{$client->slug}.json";

                        return response()->streamDownload(function () use ($template): void {
                            echo json_encode($template, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                        }, $filename, ['Content-Type' => 'application/json']);
                    }),

                Actions\Action::make('propose_mcp_configuration')
                    ->label('Propose MCP Rules / Knowledge')
                    ->icon('heroicon-o-document-plus')
                    ->visible(function () use ($client): bool {
                        $user = auth()->user();
                        if (! $user instanceof \App\Models\User) {
                            return false;
                        }

                        return app(\App\Services\Mcp\McpAuthorizationService::class)
                            ->userHasMcpPermission($user, $client, 'mcp.config_propose');
                    })
                    ->modalHeading('Propose Customer MCP Knowledge & Rules')
                    ->modalDescription('Paste validated JSON covering knowledge, rules, and (for authorized publishers) policy.')
                    ->form([
                        Forms\Components\TextInput::make('change_summary')
                            ->label('Change Summary')
                            ->maxLength(255)
                            ->required(),

                        Forms\Components\Textarea::make('config_json')
                            ->label('MCP Configuration JSON')
                            ->rows(10)
                            ->required()
                            ->default(fn () => json_encode(
                                (new \App\Services\Mcp\Rules\McpCatalogRuleValidator())->neutralTemplate(),
                                JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES
                            )),

                        Forms\Components\Toggle::make('activate_now')
                            ->label('Publish immediately (requires mcp.config_publish)')
                            ->default(false)
                            ->visible(function () use ($client): bool {
                                $user = auth()->user();

                                return $user instanceof \App\Models\User
                                    && app(\App\Services\Mcp\McpAuthorizationService::class)
                                        ->userHasMcpPermission($user, $client, 'mcp.config_publish');
                            }),
                    ])
                    ->action(function (array $data) use ($client): void {
                        $actor = auth()->user();
                        if (! $actor instanceof \App\Models\User) {
                            return;
                        }

                        $decoded = json_decode((string) ($data['config_json'] ?? ''), true);
                        if (! is_array($decoded)) {
                            Notification::make()->title('Invalid JSON')->danger()->send();

                            return;
                        }

                        $authService = app(\App\Services\Mcp\McpAuthorizationService::class);
                        $canPublish = $authService->userHasMcpPermission($actor, $client, 'mcp.config_publish');
                        $active = \App\Models\ClientMcpConfiguration::query()->forClient($client->id)->active()->first();

                        try {
                            $validated = (new \App\Services\Mcp\Rules\McpCatalogRuleValidator())->validateConfiguration(
                                $decoded,
                                allowPolicyOverrides: $canPublish,
                                existingActivePolicy: $active?->policy_json,
                            );
                        } catch (\Throwable $e) {
                            Notification::make()->title('Validation Failed')->body($e->getMessage())->danger()->persistent()->send();

                            return;
                        }

                        $version = \App\Models\ClientMcpConfiguration::nextVersionForClient((int) $client->id);
                        $config = \App\Models\ClientMcpConfiguration::create([
                            'client_id' => $client->id,
                            'version' => $version,
                            'schema_version' => (string) ($decoded['schema_version'] ?? '1.0'),
                            'status' => \App\Models\ClientMcpConfiguration::STATUS_DRAFT,
                            'knowledge_json' => $validated['knowledge'],
                            'rules_json' => $validated['rules'],
                            'policy_json' => $validated['policy'],
                            'change_summary' => (string) ($data['change_summary'] ?? "Proposal v{$version}"),
                            'created_by' => $actor->id,
                        ]);

                        if (! empty($data['activate_now']) && $canPublish) {
                            $config->activate($actor);
                            Notification::make()->title("MCP Config v{$version} Published")->success()->send();

                            return;
                        }

                        Notification::make()->title("MCP Config Draft v{$version} Saved")->success()->send();
                    }),

                Actions\Action::make('activate_mcp_draft')
                    ->label('Publish Latest Draft')
                    ->icon('heroicon-o-check-circle')
                    ->requiresConfirmation()
                    ->visible(function () use ($client): bool {
                        $user = auth()->user();
                        if (! $user instanceof \App\Models\User || ! \Illuminate\Support\Facades\Schema::hasTable('client_mcp_configurations')) {
                            return false;
                        }

                        return app(\App\Services\Mcp\McpAuthorizationService::class)->userHasMcpPermission($user, $client, 'mcp.config_publish')
                            && \App\Models\ClientMcpConfiguration::query()->forClient($client->id)->draft()->exists();
                    })
                    ->action(function () use ($client): void {
                        $actor = auth()->user();
                        $draft = \App\Models\ClientMcpConfiguration::query()->forClient($client->id)->draft()->orderByDesc('version')->first();
                        if ($actor instanceof \App\Models\User && $draft) {
                            $draft->activate($actor);
                            Notification::make()->title("MCP Config v{$draft->version} Published")->success()->send();
                        }
                    }),

                Actions\Action::make('rollback_mcp_configuration')
                    ->label('Rollback Active MCP Config')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('warning')
                    ->requiresConfirmation()
                    ->visible(function () use ($client): bool {
                        $user = auth()->user();
                        if (! $user instanceof \App\Models\User || ! \Illuminate\Support\Facades\Schema::hasTable('client_mcp_configurations')) {
                            return false;
                        }

                        return app(\App\Services\Mcp\McpAuthorizationService::class)->userHasMcpPermission($user, $client, 'mcp.config_publish')
                            && \App\Models\ClientMcpConfiguration::query()->forClient($client->id)->active()->exists();
                    })
                    ->action(function () use ($client): void {
                        $actor = auth()->user();
                        $active = \App\Models\ClientMcpConfiguration::query()->forClient($client->id)->active()->first();
                        if ($actor instanceof \App\Models\User && $active) {
                            $restored = $active->rollbackToPrevious($actor);
                            Notification::make()
                                ->title($restored ? "Rolled back to MCP Config v{$restored->version}" : 'Active MCP Config Deactivated')
                                ->success()
                                ->send();
                        }
                    }),
            ])
            ->label('MCP Catalog Rules')
            ->icon('heroicon-o-adjustments-vertical')
            ->button(),

            Actions\ViewAction::make(),
            Actions\DeleteAction::make(),
        ];
    }

    protected ?array $beforeMonitoringConfigSnapshot = null;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $manager = new \App\Services\Configuration\ClientConfigurationManager();
        $existing = is_array($this->record->monitoring_config) ? $this->record->monitoring_config : [];
        $this->beforeMonitoringConfigSnapshot = $existing;
        $submitted = is_array($data['monitoring_config'] ?? null) ? $data['monitoring_config'] : [];

        $data['monitoring_config'] = $manager->mergeFormSubmission(
            $existing,
            $submitted,
            \App\Services\Configuration\ClientConfigurationManager::PROTECTED_CLIENT_KEYS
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
                clientId: $this->record->id,
                integrationId: null,
                actorUserId: auth()->id(),
                configScope: 'client.monitoring_config',
                version: (int) ($after['_meta']['version'] ?? 1),
                changedKeys: $changed,
                before: $this->beforeMonitoringConfigSnapshot,
                after: $after,
                source: 'filament_ui',
                ipAddress: request()?->ip()
            );
        }
    }
}
