<?php

namespace App\Jobs\Security;

use App\Models\Client;
use App\Services\Connectors\Magento\MagentoCredentialCapabilityVerifier;
use App\Services\Mcp\McpUsageTracker;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Runs inside Laravel Cloud's queue worker (with Cloud APP_KEY) to verify
 * Magento MCP read-only credentials and persist non-secret results to mcp_audit_logs.
 */
class VerifyMagentoMcpCredentialsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(
        public readonly int $clientId,
        public readonly string $auditId,
        public readonly bool $allowSharedToken = false,
        public readonly string $mode = 'read',
    ) {
        $this->onQueue('default');
    }

    public function handle(
        MagentoCredentialCapabilityVerifier $verifier,
        McpUsageTracker $tracker,
    ): void {
        $client = Client::query()->find($this->clientId);
        if (! $client instanceof Client) {
            return;
        }

        $report = $verifier->verify($client, $this->allowSharedToken, $this->mode);
        $passed = (bool) ($report['least_privilege_compliant'] ?? false);

        // Normalize key names so PayloadRedactor does not mask non-secret boolean metadata flags.
        $auditPayload = $report;
        $auditPayload['dedicated_mcp_bearer_configured'] = (bool) ($report['has_dedicated_mcp_token'] ?? false);
        $auditPayload['dedicated_mcp_oauth1_configured'] = (bool) ($report['has_dedicated_mcp_oauth1'] ?? false);
        $auditPayload['dedicated_mcp_write_bearer_configured'] = (bool) ($report['has_dedicated_mcp_write_token'] ?? false);
        $auditPayload['dedicated_mcp_write_oauth1_configured'] = (bool) ($report['has_dedicated_mcp_write_oauth1'] ?? false);
        $auditPayload['shared_sync_auth_configured'] = (bool) ($report['has_shared_access_token'] ?? false);
        $auditPayload['admin_login_configured'] = (bool) ($report['has_admin_username_password'] ?? false);
        $auditPayload['direct_db_configured'] = (bool) ($report['has_direct_db_credentials'] ?? false);
        $auditPayload['isolated_from_sync_auth'] = (bool) ($report['distinct_from_sync_credentials'] ?? false);
        $auditPayload['isolated_from_read_mcp_auth'] = (bool) ($report['distinct_from_read_mcp_credentials'] ?? true);
        $auditPayload['auth_source_used'] = $report['token_source_used'] ?? null;

        unset(
            $auditPayload['has_dedicated_mcp_token'],
            $auditPayload['has_dedicated_mcp_write_token'],
            $auditPayload['has_shared_access_token'],
            $auditPayload['has_admin_username_password'],
            $auditPayload['has_direct_db_credentials'],
            $auditPayload['distinct_from_sync_credentials'],
            $auditPayload['distinct_from_read_mcp_credentials'],
            $auditPayload['token_source_used'],
        );

        $tracker->recordAuditEvent(
            eventType: 'mcp_credential_verification',
            status: $passed ? 'success' : 'failed',
            httpStatus: $passed ? 200 : 422,
            client: $client,
            params: $auditPayload,
            errorCode: $passed ? null : 'credential_verification_failed',
            correlationId: $this->auditId,
        );
    }
}
