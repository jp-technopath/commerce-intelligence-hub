<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Additive non-blocking composite indexes for Findings Dashboard performance.
     * Uses ALGORITHM=INPLACE, LOCK=NONE on MySQL/MariaDB and falls back to Schema::table on SQLite.
     */
    public function up(): void
    {
        $this->addIndexSafely(
            'commerce_orders',
            'idx_comm_orders_canon_valid_date',
            ['client_id', 'canonical_account_id', 'is_valid', 'order_date']
        );
        $this->addIndexSafely(
            'commerce_orders',
            'idx_comm_orders_hash_valid_date',
            ['client_id', 'customer_identity_hash', 'is_valid', 'order_date']
        );
        $this->addIndexSafely(
            'commerce_orders',
            'idx_comm_orders_client_id_curr',
            ['client_id', 'id', 'currency']
        );
        $this->addIndexSafely(
            'commerce_customer_identity_mappings',
            'idx_cust_id_map_active_canon_val',
            ['client_id', 'identity_type', 'is_active', 'canonical_account_id', 'identity_value']
        );
        $this->addIndexSafely(
            'sync_logs',
            'idx_sync_logs_integration_id_pk',
            ['integration_id', 'id']
        );
        $this->addIndexSafely(
            'findings',
            'idx_findings_client_status_pillar_prio',
            ['client_id', 'status', 'finding_pillar', 'priority_score']
        );
    }

    public function down(): void
    {
        $this->dropIndexSafely('findings', 'idx_findings_client_status_pillar_prio');
        $this->dropIndexSafely('sync_logs', 'idx_sync_logs_integration_id_pk');
        $this->dropIndexSafely('commerce_customer_identity_mappings', 'idx_cust_id_map_active_canon_val');
        $this->dropIndexSafely('commerce_orders', 'idx_comm_orders_client_id_curr');
        $this->dropIndexSafely('commerce_orders', 'idx_comm_orders_hash_valid_date');
        $this->dropIndexSafely('commerce_orders', 'idx_comm_orders_canon_valid_date');
    }

    /**
     * @param  array<int, string>  $columns
     */
    protected function addIndexSafely(string $table, string $indexName, array $columns): void
    {
        if (! Schema::hasTable($table) || $this->indexExists($table, $indexName)) {
            return;
        }

        $driver = DB::connection()->getDriverName();
        if (in_array($driver, ['mysql', 'mariadb'], true)) {
            $colsSql = implode(', ', array_map(fn (string $c) => "`{$c}`", $columns));
            DB::statement("ALTER TABLE `{$table}` ADD INDEX `{$indexName}` ({$colsSql}), ALGORITHM=INPLACE, LOCK=NONE");
            return;
        }

        Schema::table($table, function (Blueprint $bp) use ($columns, $indexName): void {
            $bp->index($columns, $indexName);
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
