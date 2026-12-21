<?php

namespace App\Console\Commands;

use App\Jobs\Security\VerifyMagentoMcpCredentialsJob;
use App\Models\Client;
use App\Models\McpAuditLog;
use App\Services\Connectors\Magento\MagentoCredentialCapabilityVerifier;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class VerifyMagentoMcpCredentialsCommand extends Command
{
    protected $signature = 'mcp:verify-magento-credentials
                            {client : Client ID or slug}
                            {--mode=read : Credential profile to verify (read or write)}
                            {--dispatch : Queue verification inside Laravel Cloud worker (uses Cloud APP_KEY)}
                            {--status : Read latest or --audit-id Cloud verification result from mcp_audit_logs}
                            {--audit-id= : Correlation ID of a dispatched verification job}
                            {--allow-shared-token : Probe using shared access_token if mcp_access_token is not yet configured}
                            {--json : Emit machine-readable JSON}';

    protected $description = 'Verify non-secret Magento MCP token/OAuth1 capabilities (ensuring catalog/store read access without orders or customer PII access).';

    public function handle(MagentoCredentialCapabilityVerifier $verifier): int
    {
        $identifier = (string) $this->argument('client');

        $client = ctype_digit($identifier)
            ? Client::query()->find((int) $identifier)
            : Client::query()->where('slug', $identifier)->first();

        if (! $client) {
            $this->error("Client [{$identifier}] not found.");

            return self::FAILURE;
        }

        $mode = strtolower(trim((string) ($this->option('mode') ?? 'read')));
        if (! in_array($mode, ['read', 'write'], true)) {
            $this->error("Invalid --mode [{$mode}]. Expected 'read' or 'write'.");

            return self::FAILURE;
        }

        if ((bool) $this->option('dispatch')) {
            $auditId = (string) Str::uuid();
            VerifyMagentoMcpCredentialsJob::dispatch(
                clientId: (int) $client->id,
                auditId: $auditId,
                allowSharedToken: (bool) $this->option('allow-shared-token'),
                mode: $mode,
            );

            $payload = [
                'status' => 'dispatched',
                'mode' => $mode,
                'client_slug' => $client->slug,
                'audit_id' => $auditId,
            ];

            if ((bool) $this->option('json')) {
                $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
            } else {
                $this->info("Dispatched Magento MCP credential verification job for [{$client->slug}] (audit_id={$auditId}).");
            }

            return self::SUCCESS;
        }

        if ((bool) $this->option('status')) {
            $auditId = $this->option('audit-id') ? (string) $this->option('audit-id') : null;

            $log = McpAuditLog::query()
                ->where('client_id', $client->id)
                ->where('event_type', 'mcp_credential_verification')
                ->when($auditId !== null, static fn ($q) => $q->where('correlation_id', $auditId))
                ->orderByDesc('id')
                ->first();

            if (! $log) {
                $pending = [
                    'status' => 'pending_or_not_run',
                    'client_slug' => $client->slug,
                    'audit_id' => $auditId,
                ];
                $this->line(json_encode($pending, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');

                return self::FAILURE;
            }

            $report = is_array($log->redacted_params_json) ? $log->redacted_params_json : [];
            $report['audit_id'] = $log->correlation_id;
            $report['verified_at'] = $log->created_at?->toIso8601String();

            if ((bool) $this->option('json')) {
                $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
            } else {
                $this->renderReportText($client, $report);
            }

            return ! empty($report['least_privilege_compliant']) ? self::SUCCESS : self::FAILURE;
        }

        $report = $verifier->verify($client, (bool) $this->option('allow-shared-token'), $mode);

        if ((bool) $this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->renderReportText($client, $report);
        }

        return ! empty($report['least_privilege_compliant']) ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function renderReportText(Client $client, array $report): void
    {
        $source = $report['token_source_used'] ?? $report['auth_source_used'] ?? 'none';
        $isolated = ! empty($report['distinct_from_sync_credentials'] ?? $report['isolated_from_sync_auth'] ?? false);

        $this->info("Magento MCP Credential Verification [{$client->name} / {$client->slug}]");
        $this->line('Auth scheme: ' . ($report['auth_scheme_used'] ?? 'none') . ' (' . $source . ')');
        $this->line('Distinct from sync credentials: ' . ($isolated ? 'YES' : 'NO'));
        $this->line('Store views read: ' . (! empty($report['store_views_read_granted']) ? 'YES' : 'NO'));
        $this->line('Catalog products read: ' . (! empty($report['catalog_products_read_granted']) ? 'YES' : 'NO'));
        $this->line('Attributes read: ' . (! empty($report['attributes_read_granted']) ? 'YES' : 'NO'));
        $this->line('Categories read: ' . (! empty($report['categories_read_granted']) ? 'YES' : 'NO'));
        $this->line('Inventory read: ' . (! empty($report['inventory_read_granted']) ? 'YES' : 'NO'));
        $this->line('Over-privileged Orders access: ' . (! empty($report['overprivileged_orders_access']) ? 'YES (REVOKE ACL)' : 'NO'));
        $this->line('Over-privileged Customers PII access: ' . (! empty($report['overprivileged_customers_pii_access']) ? 'YES (REVOKE ACL)' : 'NO'));
        $this->line('Least-privilege compliant: ' . (! empty($report['least_privilege_compliant']) ? 'YES' : 'NO'));
        if (! empty($report['error'])) {
            $this->warn('Error: ' . $report['error']);
        }
    }
}
