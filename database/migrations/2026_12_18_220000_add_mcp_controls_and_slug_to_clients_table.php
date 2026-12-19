<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('clients')) {
            return;
        }

        $hasSlug = Schema::hasColumn('clients', 'slug');
        $hasMcpEnabled = Schema::hasColumn('clients', 'mcp_enabled');
        $hasMcpDisabledAt = Schema::hasColumn('clients', 'mcp_disabled_at');
        $hasMcpDisabledReason = Schema::hasColumn('clients', 'mcp_disabled_reason');

        if (! $hasSlug || ! $hasMcpEnabled || ! $hasMcpDisabledAt || ! $hasMcpDisabledReason) {
            Schema::table('clients', function (Blueprint $table) use (
                $hasSlug,
                $hasMcpEnabled,
                $hasMcpDisabledAt,
                $hasMcpDisabledReason,
            ): void {
                if (! $hasSlug) {
                    $table->string('slug', 100)->nullable()->after('name');
                }
                if (! $hasMcpEnabled) {
                    $table->boolean('mcp_enabled')->default(false)->after('status');
                }
                if (! $hasMcpDisabledAt) {
                    $table->timestamp('mcp_disabled_at')->nullable()->after('mcp_enabled');
                }
                if (! $hasMcpDisabledReason) {
                    $table->string('mcp_disabled_reason', 255)->nullable()->after('mcp_disabled_at');
                }
            });
        }

        // Backfill deterministic unique slugs for existing client rows when column is present.
        if (Schema::hasColumn('clients', 'slug')) {
            $existing = DB::table('clients')->select('id', 'name', 'slug')->orderBy('id')->get();
            $usedSlugs = $existing
                ->pluck('slug')
                ->filter(static fn ($s): bool => is_string($s) && $s !== '')
                ->values()
                ->all();

            foreach ($existing as $row) {
                if (is_string($row->slug) && $row->slug !== '') {
                    continue;
                }

                $base = Str::slug((string) ($row->name ?? '')) ?: "client-{$row->id}";
                $base = Str::limit($base, 88, '');
                $candidate = $base;
                if (in_array($candidate, $usedSlugs, true)) {
                    $candidate = "{$base}-{$row->id}";
                }
                $usedSlugs[] = $candidate;

                DB::table('clients')
                    ->where('id', $row->id)
                    ->update(['slug' => $candidate]);
            }
        }

        // Keep MCP strictly disabled for all pre-existing clients.
        if (Schema::hasColumn('clients', 'mcp_enabled')) {
            DB::table('clients')->whereNull('mcp_enabled')->update(['mcp_enabled' => false]);
        }

        $this->addIndexSafely('clients', 'clients_slug_unique', ['slug'], unique: true);
        $this->addIndexSafely('clients', 'clients_mcp_enabled_index', ['mcp_enabled'], unique: false);
    }

    public function down(): void
    {
        if (! Schema::hasTable('clients')) {
            return;
        }

        $this->dropIndexSafely('clients', 'clients_slug_unique');
        $this->dropIndexSafely('clients', 'clients_mcp_enabled_index');

        $columnsToDrop = array_values(array_filter(
            ['slug', 'mcp_enabled', 'mcp_disabled_at', 'mcp_disabled_reason'],
            static fn (string $column): bool => Schema::hasColumn('clients', $column),
        ));

        if ($columnsToDrop !== []) {
            Schema::table('clients', function (Blueprint $table) use ($columnsToDrop): void {
                $table->dropColumn($columnsToDrop);
            });
        }
    }

    /**
     * @param  array<int, string>  $columns
     */
    protected function addIndexSafely(string $table, string $indexName, array $columns, bool $unique = false): void
    {
        if (! Schema::hasTable($table) || $this->indexExists($table, $indexName)) {
            return;
        }

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $colsSql = implode(', ', array_map(static fn (string $c): string => "`{$c}`", $columns));
            $kind = $unique ? 'UNIQUE INDEX' : 'INDEX';
            DB::statement("ALTER TABLE `{$table}` ADD {$kind} `{$indexName}` ({$colsSql}), ALGORITHM=INPLACE, LOCK=NONE");

            return;
        }

        Schema::table($table, function (Blueprint $bp) use ($columns, $indexName, $unique): void {
            if ($unique) {
                $bp->unique($columns, $indexName);
            } else {
                $bp->index($columns, $indexName);
            }
        });
    }

    protected function dropIndexSafely(string $table, string $indexName): void
    {
        if (! Schema::hasTable($table) || ! $this->indexExists($table, $indexName)) {
            return;
        }

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            DB::statement("ALTER TABLE `{$table}` DROP INDEX `{$indexName}`, ALGORITHM=INPLACE, LOCK=NONE");

            return;
        }

        Schema::table($table, function (Blueprint $bp) use ($indexName): void {
            $bp->dropIndex($indexName);
        });
    }

    protected function indexExists(string $table, string $indexName): bool
    {
        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $rows = DB::select("SHOW INDEX FROM `{$table}` WHERE Key_name = ?", [$indexName]);

            return ! empty($rows);
        }

        if ($driver === 'sqlite') {
            $rows = DB::select("PRAGMA index_list('{$table}')");
            foreach ($rows as $row) {
                if (($row->name ?? null) === $indexName) {
                    return true;
                }
            }

            return false;
        }

        return Schema::hasIndex($table, $indexName);
    }
};
