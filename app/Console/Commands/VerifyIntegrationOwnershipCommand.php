<?php

namespace App\Console\Commands;

use App\Jobs\Security\VerifyIntegrationOwnershipJob;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

class VerifyIntegrationOwnershipCommand extends Command
{
    protected $signature = 'forge:verify-integration-ownership
                            {--dispatch : Queue the worker job to verify decrypted live Magento endpoint hosts}
                            {--status : Print the latest cached live ownership verification result}';

    protected $description = 'Dispatch or inspect read-only worker verification of commerce integration endpoint ownership (sanitized hostnames only)';

    public function handle(): int
    {
        if ($this->option('dispatch')) {
            $auditId = (string) Str::uuid();
            VerifyIntegrationOwnershipJob::dispatch($auditId);
            $this->line(json_encode([
                'status'   => 'dispatched',
                'audit_id' => $auditId,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $result = Cache::get(VerifyIntegrationOwnershipJob::CACHE_KEY);
        if (! is_array($result)) {
            $this->line(json_encode([
                'status' => 'pending_or_not_run',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
