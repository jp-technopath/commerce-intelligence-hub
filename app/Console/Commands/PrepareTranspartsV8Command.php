<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Client;
use App\Services\Mcp\TranspartsPilotConfigurationBuilder;
use Illuminate\Console\Command;

/**
 * Dry-run & local preview command for Transparts Phase 4A.1 customer intelligence (`v8`).
 * Never modifies production database state unless explicitly run against a local/testing DB.
 */
class PrepareTranspartsV8Command extends Command
{
    protected $signature = 'mcp:prepare-transparts-v8
                            {client=transpart : Client slug}
                            {--json : Output full structured v7-vs-v8 diff payload}';

    protected $description = 'Preview Transparts Phase 4A.1 customer intelligence & rules configuration (v8) in strict read-only dry-run mode.';

    public function handle(TranspartsPilotConfigurationBuilder $builder): int
    {
        $slug = trim((string) $this->argument('client'));
        $client = Client::query()->where('slug', $slug)->first();

        if (! $client instanceof Client) {
            $this->error("Client [{$slug}] was not found.");

            return self::FAILURE;
        }

        $v7 = $builder->buildV7Payload($client);
        $v8 = $builder->buildV8Payload($client);

        $out = [
            'applied' => false,
            'client_slug' => $client->slug,
            'previous_active_version' => $v8['previous_active_version'],
            'next_version' => $v8['next_version'],
            'change_summary' => $v8['change_summary'],
            'added_or_updated_rules' => [
                'dynamic_content_patterns' => $v8['rules']['dynamic_content_patterns'] ?? null,
                'spelling_and_quality_rules' => $v8['rules']['spelling_and_quality_rules'] ?? null,
                'catalog_inconsistency_rules' => $v8['rules']['catalog_inconsistency_rules'] ?? null,
            ],
            'policy_unchanged' => ($v7['policy'] === $v8['policy']),
            'v8_payload' => $v8,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->info("Dry-run Transparts v8 preview ready for [{$client->slug}] (next version v{$v8['next_version']}). No database rows were modified.");
        }

        return self::SUCCESS;
    }
}
