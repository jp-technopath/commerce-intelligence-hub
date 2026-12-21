<?php

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('client_mcp_configurations') && Schema::hasTable('clients')) {
            Schema::create('client_mcp_configurations', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
                $table->unsignedInteger('version');
                $table->string('schema_version', 20)->default('1.0');
                $table->string('status', 30)->default('draft');
                $table->json('knowledge_json')->nullable();
                $table->json('rules_json')->nullable();
                $table->json('policy_json')->nullable();
                $table->string('config_hash', 64);
                $table->string('change_summary', 255)->nullable();
                $table->unsignedInteger('previous_active_version')->nullable();
                $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
                $table->foreignId('activated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('activated_at')->nullable();
                $table->timestamps();

                $table->unique(['client_id', 'version'], 'client_mcp_cfg_client_version_uniq');
                $table->index(['client_id', 'status'], 'client_mcp_cfg_client_status_idx');
            });
        }

        if (Schema::hasTable('mcp_audit_logs')) {
            $addTrafficCategory = ! Schema::hasColumn('mcp_audit_logs', 'traffic_category');
            $addOutbound = ! Schema::hasColumn('mcp_audit_logs', 'outbound_api_calls');
            $addCacheHits = ! Schema::hasColumn('mcp_audit_logs', 'cache_hits');
            $addCacheMisses = ! Schema::hasColumn('mcp_audit_logs', 'cache_misses');

            if ($addTrafficCategory || $addOutbound || $addCacheHits || $addCacheMisses) {
                Schema::table('mcp_audit_logs', function (Blueprint $table) use (
                    $addTrafficCategory,
                    $addOutbound,
                    $addCacheHits,
                    $addCacheMisses,
                ): void {
                    if ($addTrafficCategory) {
                        $table->string('traffic_category', 32)->default('protocol')->after('event_type')->index('mcp_audit_traffic_cat_idx');
                    }
                    if ($addOutbound) {
                        $table->unsignedInteger('outbound_api_calls')->default(0)->after('response_bytes');
                    }
                    if ($addCacheHits) {
                        $table->unsignedInteger('cache_hits')->default(0)->after('outbound_api_calls');
                    }
                    if ($addCacheMisses) {
                        $table->unsignedInteger('cache_misses')->default(0)->after('cache_hits');
                    }
                });
            }

            if ($addTrafficCategory) {
                $diagnosticTools = ['ping', 'who_am_i', 'connection_diagnostics'];
                DB::table('mcp_audit_logs')
                    ->where('event_type', 'mcp_tool_call')
                    ->whereIn('tool_name', $diagnosticTools)
                    ->update(['traffic_category' => 'diagnostic_tool']);

                DB::table('mcp_audit_logs')
                    ->where('event_type', 'mcp_tool_call')
                    ->whereNotNull('tool_name')
                    ->whereNotIn('tool_name', $diagnosticTools)
                    ->update(['traffic_category' => 'commerce_tool']);
            }
        }

        if (Schema::hasTable('mcp_usage_daily_rollups')) {
            $addTrafficCategory = ! Schema::hasColumn('mcp_usage_daily_rollups', 'traffic_category');
            $addOutbound = ! Schema::hasColumn('mcp_usage_daily_rollups', 'outbound_api_calls');
            $addCacheHits = ! Schema::hasColumn('mcp_usage_daily_rollups', 'cache_hits');
            $addCacheMisses = ! Schema::hasColumn('mcp_usage_daily_rollups', 'cache_misses');

            if ($addTrafficCategory || $addOutbound || $addCacheHits || $addCacheMisses) {
                Schema::table('mcp_usage_daily_rollups', function (Blueprint $table) use (
                    $addTrafficCategory,
                    $addOutbound,
                    $addCacheHits,
                    $addCacheMisses,
                ): void {
                    if ($addTrafficCategory) {
                        $table->string('traffic_category', 32)->default('protocol')->after('tool_name')->index('mcp_rollup_traffic_cat_idx');
                    }
                    if ($addOutbound) {
                        $table->unsignedBigInteger('outbound_api_calls')->default(0)->after('total_response_bytes');
                    }
                    if ($addCacheHits) {
                        $table->unsignedBigInteger('cache_hits')->default(0)->after('outbound_api_calls');
                    }
                    if ($addCacheMisses) {
                        $table->unsignedBigInteger('cache_misses')->default(0)->after('cache_hits');
                    }
                });
            }

            if ($addTrafficCategory) {
                $diagnosticTools = ['ping', 'who_am_i', 'connection_diagnostics'];
                DB::table('mcp_usage_daily_rollups')
                    ->whereIn('tool_name', $diagnosticTools)
                    ->update(['traffic_category' => 'diagnostic_tool']);

                DB::table('mcp_usage_daily_rollups')
                    ->where('tool_name', 'not like', 'rpc:%')
                    ->whereNotIn('tool_name', $diagnosticTools)
                    ->update(['traffic_category' => 'commerce_tool']);
            }
        }

        $this->seedMcpPermissionsOnExistingRoles();
    }

    public function down(): void
    {
        if (Schema::hasTable('mcp_usage_daily_rollups')) {
            $cols = array_values(array_filter(
                ['traffic_category', 'outbound_api_calls', 'cache_hits', 'cache_misses'],
                static fn (string $c): bool => Schema::hasColumn('mcp_usage_daily_rollups', $c),
            ));
            if (in_array('traffic_category', $cols, true)) {
                try {
                    Schema::table('mcp_usage_daily_rollups', function (Blueprint $table): void {
                        $table->dropIndex('mcp_rollup_traffic_cat_idx');
                    });
                } catch (\Throwable) {
                }
            }
            if ($cols !== []) {
                Schema::table('mcp_usage_daily_rollups', function (Blueprint $table) use ($cols): void {
                    $table->dropColumn($cols);
                });
            }
        }

        if (Schema::hasTable('mcp_audit_logs')) {
            $cols = array_values(array_filter(
                ['traffic_category', 'outbound_api_calls', 'cache_hits', 'cache_misses'],
                static fn (string $c): bool => Schema::hasColumn('mcp_audit_logs', $c),
            ));
            if (in_array('traffic_category', $cols, true)) {
                try {
                    Schema::table('mcp_audit_logs', function (Blueprint $table): void {
                        $table->dropIndex('mcp_audit_traffic_cat_idx');
                    });
                } catch (\Throwable) {
                }
            }
            if ($cols !== []) {
                Schema::table('mcp_audit_logs', function (Blueprint $table) use ($cols): void {
                    $table->dropColumn($cols);
                });
            }
        }

        Schema::dropIfExists('client_mcp_configurations');
    }

    private function seedMcpPermissionsOnExistingRoles(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $actions = ['catalog_read', 'config_view', 'config_propose', 'config_publish', 'access_manage'];
        $permissionIds = [];

        foreach ($actions as $action) {
            $name = "mcp.{$action}";
            $permission = Permission::firstOrCreate(
                ['name' => $name],
                ['description' => "Allows {$action} on mcp"],
            );
            $permissionIds[$name] = $permission->id;
        }

        $roleMap = [
            Role::ROLE_SUPER_ADMIN => array_values($permissionIds),
            'Super Admin' => array_values($permissionIds),
            Role::ROLE_CUSTOMER_ADMIN => [
                $permissionIds['mcp.catalog_read'],
                $permissionIds['mcp.config_view'],
                $permissionIds['mcp.config_propose'],
            ],
            Role::ROLE_PRODUCT_OWNER => [
                $permissionIds['mcp.catalog_read'],
                $permissionIds['mcp.config_view'],
                $permissionIds['mcp.config_propose'],
                $permissionIds['mcp.config_publish'],
            ],
            Role::ROLE_ANALYST => [
                $permissionIds['mcp.catalog_read'],
                $permissionIds['mcp.config_view'],
                $permissionIds['mcp.config_propose'],
            ],
            Role::ROLE_ENGINEER => [
                $permissionIds['mcp.catalog_read'],
                $permissionIds['mcp.config_view'],
            ],
        ];

        foreach ($roleMap as $roleName => $ids) {
            $role = Role::where('name', $roleName)->first();
            if ($role) {
                $role->permissions()->syncWithoutDetaching($ids);
            }
        }
    }
};
