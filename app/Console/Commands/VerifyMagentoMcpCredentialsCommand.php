<?php

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\Connectors\Magento\MagentoCredentialCapabilityVerifier;
use Illuminate\Console\Command;

class VerifyMagentoMcpCredentialsCommand extends Command
{
    protected $signature = 'mcp:verify-magento-credentials
                            {client : Client ID or slug}
                            {--allow-shared-token : Probe using shared access_token if mcp_access_token is not yet configured}
                            {--json : Emit machine-readable JSON}';

    protected $description = 'Verify non-secret Magento MCP token capabilities (ensuring catalog/store read access without orders or customer PII access).';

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

        $report = $verifier->verify($client, (bool) $this->option('allow-shared-token'));

        if ((bool) $this->option('json')) {
            $this->line(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->info("Magento MCP Credential Verification [{$client->name} / {$client->slug}]");
            $this->line('Dedicated mcp_access_token configured: ' . ($report['has_dedicated_mcp_token'] ? 'YES' : 'NO'));
            $this->line('Token source probed: ' . ($report['token_source_used'] ?? 'none'));
            $this->line('Store views read: ' . ($report['store_views_read_granted'] ? 'YES' : 'NO'));
            $this->line('Catalog products read: ' . ($report['catalog_products_read_granted'] ? 'YES' : 'NO'));
            $this->line('Over-privileged Orders access: ' . ($report['overprivileged_orders_access'] ? 'YES (REVOKE ACL)' : 'NO'));
            $this->line('Over-privileged Customers PII access: ' . ($report['overprivileged_customers_pii_access'] ? 'YES (REVOKE ACL)' : 'NO'));
            $this->line('Least-privilege compliant: ' . ($report['least_privilege_compliant'] ? 'YES' : 'NO'));
            if ($report['error']) {
                $this->warn('Error: ' . $report['error']);
            }
        }

        return $report['least_privilege_compliant'] ? self::SUCCESS : self::FAILURE;
    }
}
