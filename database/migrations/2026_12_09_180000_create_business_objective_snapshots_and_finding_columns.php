<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('client_business_objective_snapshots')) {
            Schema::create('client_business_objective_snapshots', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
                $table->unsignedBigInteger('configuration_id')->nullable();
                $table->unsignedInteger('config_version')->default(1);
                $table->string('config_hash', 64);
                $table->string('evidence_hash', 64);
                $table->string('objective_uid', 96);
                $table->string('objective_key', 64);
                $table->string('name', 160);
                $table->string('objective_type', 40);
                $table->string('origin_type', 40);
                $table->string('verification_status', 48);
                $table->string('satisfaction_mode', 24)->default('single');
                $table->string('strategic_goal', 120);
                $table->unsignedBigInteger('project_id')->nullable();
                $table->string('default_pm_project_key', 32)->nullable();
                $table->string('responsible_role', 64)->nullable();
                $table->unsignedBigInteger('responsible_user_id')->nullable();
                $table->string('metric_key', 80);
                $table->string('metric_unit', 32)->default('currency');
                $table->string('currency_code', 3)->default('USD');
                $table->string('timezone', 64)->default('America/New_York');
                $table->string('evaluation_mode', 32)->default('live');
                $table->unsignedInteger('revision_number')->default(1);
                $table->string('period_key', 80);
                $table->boolean('is_period_closed')->default(true);
                $table->boolean('is_active_scorecard')->default(false);
                $table->date('window_start');
                $table->date('window_end');
                $table->date('baseline_start')->nullable();
                $table->date('baseline_end')->nullable();
                $table->decimal('actual_value', 15, 2)->nullable();
                $table->decimal('annualized_actual_value', 15, 2)->nullable();
                $table->decimal('baseline_value', 15, 2)->nullable();
                $table->decimal('annualized_baseline_value', 15, 2)->nullable();
                $table->decimal('comparable_ytd_baseline_value', 15, 2)->nullable();
                $table->decimal('target_value', 15, 2)->nullable();
                $table->decimal('expected_paced_value', 15, 2)->nullable();
                $table->decimal('delta_amount', 15, 2)->nullable();
                $table->decimal('delta_pct', 10, 2)->nullable();
                $table->decimal('comparable_ytd_delta_pct', 10, 2)->nullable();
                $table->decimal('target_achievement_pct', 10, 2)->nullable();
                $table->decimal('paced_variance_pct', 10, 2)->nullable();
                $table->unsignedSmallInteger('consecutive_qualifying_periods')->default(0);
                $table->string('evaluation_state', 40);
                $table->string('valence', 24);
                $table->decimal('confidence_score', 4, 2)->nullable();
                $table->string('freshness_state', 32)->default('verified');
                $table->timestamp('latest_source_sync_at')->nullable();
                $table->date('latest_source_data_date')->nullable();
                $table->unsignedBigInteger('linked_finding_id')->nullable();
                $table->unsignedBigInteger('supersedes_snapshot_id')->nullable();
                $table->string('revision_reason', 64)->nullable();
                $table->string('overlap_group_key', 80)->nullable();
                $table->json('objective_definition_json');
                $table->json('alternatives_json')->nullable();
                $table->json('evidence_summary_json');
                $table->timestamp('as_of_at')->nullable();
                $table->timestamp('evaluated_at');
                $table->timestamp('last_verified_at')->nullable();
                $table->timestamps();

                $table->unique(
                    ['client_id', 'objective_key', 'period_key', 'config_version', 'config_hash', 'evaluation_mode', 'revision_number'],
                    'uq_obj_snap_ver'
                );
                $table->index(['client_id', 'evaluation_mode', 'is_active_scorecard'], 'idx_obj_active_scorecard');
                $table->index(['objective_uid', 'evaluated_at'], 'idx_obj_uid_eval');
            });
        }

        if (Schema::hasTable('findings')) {
            Schema::table('findings', function (Blueprint $table): void {
                if (! Schema::hasColumn('findings', 'finding_valence')) {
                    $table->string('finding_valence', 24)->nullable()->after('finding_pillar');
                }
                if (! Schema::hasColumn('findings', 'objective_uid')) {
                    $table->string('objective_uid', 96)->nullable()->after('source_id');
                }
                if (! Schema::hasColumn('findings', 'objective_key')) {
                    $table->string('objective_key', 64)->nullable()->after('objective_uid');
                }
                if (! Schema::hasColumn('findings', 'objective_dedupe_key')) {
                    $table->string('objective_dedupe_key', 120)->nullable()->after('objective_key');
                }
                if (! Schema::hasColumn('findings', 'objective_snapshot_id')) {
                    $table->unsignedBigInteger('objective_snapshot_id')->nullable()->after('objective_dedupe_key');
                }
            });

            $this->addIndexSafely(
                'findings',
                'idx_findings_pillar_valence',
                ['client_id', 'finding_pillar', 'finding_valence', 'status']
            );
            $this->addIndexSafely(
                'findings',
                'idx_findings_objective_status',
                ['client_id', 'objective_key', 'status']
            );
            $this->addIndexSafely(
                'findings',
                'uq_findings_objective_dedupe',
                ['client_id', 'objective_dedupe_key'],
                unique: true
            );
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('findings')) {
            $this->dropIndexSafely('findings', 'uq_findings_objective_dedupe');
            $this->dropIndexSafely('findings', 'idx_findings_objective_status');
            $this->dropIndexSafely('findings', 'idx_findings_pillar_valence');

            Schema::table('findings', function (Blueprint $table): void {
                foreach (['objective_snapshot_id', 'objective_dedupe_key', 'objective_key', 'objective_uid', 'finding_valence'] as $col) {
                    if (Schema::hasColumn('findings', $col)) {
                        $table->dropColumn($col);
                    }
                }
            });
        }

        Schema::dropIfExists('client_business_objective_snapshots');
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
            $colsSql = implode(', ', array_map(fn (string $c) => "`{$c}`", $columns));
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
