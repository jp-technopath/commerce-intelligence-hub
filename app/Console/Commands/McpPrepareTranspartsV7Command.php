<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Client;
use App\Models\User;
use App\Services\Mcp\TranspartsPilotConfigurationBuilder;
use Illuminate\Console\Command;

class McpPrepareTranspartsV7Command extends Command
{
    protected $signature = 'mcp:prepare-transparts-v7
                            {client=transpart : Client slug or ID}
                            {--apply : Persist and activate the new configuration version}
                            {--actor-id=2 : Authorizing internal user ID with mcp.config_publish}
                            {--json : Emit machine-readable JSON}';

    protected $description = 'Preview or apply Phase 4A versioned Transparts customer intelligence & 3-tier catalog rules.';

    public function handle(TranspartsPilotConfigurationBuilder $builder): int
    {
        $identifier = (string) $this->argument('client');
        $client = ctype_digit($identifier)
            ? Client::query()->find((int) $identifier)
            : Client::query()->where('slug', $identifier)->first();

        if (! $client instanceof Client) {
            $this->error("Client [{$identifier}] not found.");

            return self::FAILURE;
        }

        if (! (bool) $this->option('apply')) {
            $preview = $builder->buildV7Payload($client);
            $preview['applied'] = false;

            if ((bool) $this->option('json')) {
                $this->line(json_encode($preview, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
            } else {
                $this->info("Dry-run preview for [{$client->slug}] next version v{$preview['next_version']} (pass --apply to activate).");
            }

            return self::SUCCESS;
        }

        $actor = User::query()->find((int) $this->option('actor-id'));
        if (! $actor instanceof User) {
            $this->error('Valid --actor-id user is required to apply configuration.');

            return self::FAILURE;
        }

        $activated = $builder->createAndActivate($client, $actor);

        $out = [
            'applied' => true,
            'client_slug' => $client->slug,
            'version' => $activated->version,
            'status' => $activated->status,
            'config_hash' => $activated->config_hash,
            'activated_at' => $activated->activated_at?->toIso8601String(),
        ];

        if ((bool) $this->option('json')) {
            $this->line(json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) ?: '{}');
        } else {
            $this->info("Activated configuration v{$activated->version} for [{$client->slug}].");
        }

        return self::SUCCESS;
    }
}
