<?php

declare(strict_types=1);

use App\Models\Permission;
use App\Models\Role;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('clients')) {
            $addWritesEnabled = ! Schema::hasColumn('clients', 'mcp_writes_enabled');
            $addWritesDisabledAt = ! Schema::hasColumn('clients', 'mcp_writes_disabled_at');
            $addWritesDisabledReason = ! Schema::hasColumn('clients', 'mcp_writes_disabled_reason');

            if ($addWritesEnabled || $addWritesDisabledAt || $addWritesDisabledReason) {
                Schema::table('clients', function (Blueprint $table) use (
                    $addWritesEnabled,
                    $addWritesDisabledAt,
                    $addWritesDisabledReason,
                ): void {
                    if ($addWritesEnabled) {
                        $table->boolean('mcp_writes_enabled')->default(false)->after('mcp_pilot_approved');
                    }
                    if ($addWritesDisabledAt) {
                        $table->timestamp('mcp_writes_disabled_at')->nullable()->after('mcp_writes_enabled');
                    }
                    if ($addWritesDisabledReason) {
                        $table->string('mcp_writes_disabled_reason', 255)->nullable()->after('mcp_writes_disabled_at');
                    }
                });
            }
        }

        if (! Schema::hasTable('mcp_content_proposals') && Schema::hasTable('clients')) {
            Schema::create('mcp_content_proposals', function (Blueprint $table): void {
                $table->id();
                $table->uuid('uuid')->unique('mcp_cprop_uuid_uniq');
                $table->foreignId('client_id')
                    ->constrained('clients', 'id', 'mcp_cprop_client_fk')
                    ->cascadeOnDelete();
                $table->foreignId('integration_id')
                    ->nullable()
                    ->constrained('integrations', 'id', 'mcp_cprop_integ_fk')
                    ->nullOnDelete();
                $table->string('proposal_type', 24)->default('content_update');
                $table->unsignedBigInteger('rollback_of_proposal_id')->nullable();
                $table->string('platform', 40)->default('adobe_commerce');
                $table->string('sku', 128);
                $table->unsignedBigInteger('magento_product_id')->nullable();
                $table->string('store_code', 64);
                $table->unsignedInteger('configuration_version')->nullable();
                $table->string('config_hash', 64)->nullable();
                $table->string('customer_intelligence_fingerprint', 64)->nullable();
                $table->string('status', 40)->default('pending_approval');
                $table->json('changed_fields_json');
                $table->json('before_values_json');
                $table->json('proposed_values_json');
                $table->json('after_values_json')->nullable();
                $table->string('baseline_fingerprint', 64);
                $table->string('approved_baseline_fingerprint', 64)->nullable();
                $table->string('approved_config_hash', 64)->nullable();
                $table->json('validation_result_json')->nullable();
                $table->json('attribute_scope_snapshot_json')->nullable();
                $table->json('verification_result_json')->nullable();
                $table->text('rationale')->nullable();
                $table->string('idempotency_key', 128)->nullable();
                $table->string('execution_lock_token', 64)->nullable();
                $table->foreignId('proposed_by_user_id')
                    ->nullable()
                    ->constrained('users', 'id', 'mcp_cprop_proposer_fk')
                    ->nullOnDelete();
                $table->string('proposed_oauth_client_id', 100)->nullable();
                $table->foreignId('reviewed_by_user_id')
                    ->nullable()
                    ->constrained('users', 'id', 'mcp_cprop_reviewer_fk')
                    ->nullOnDelete();
                $table->timestamp('reviewed_at')->nullable();
                $table->text('review_notes')->nullable();
                $table->foreignId('approved_by_user_id')
                    ->nullable()
                    ->constrained('users', 'id', 'mcp_cprop_approver_fk')
                    ->nullOnDelete();
                $table->timestamp('approved_at')->nullable();
                $table->foreignId('executed_by_user_id')
                    ->nullable()
                    ->constrained('users', 'id', 'mcp_cprop_executor_fk')
                    ->nullOnDelete();
                $table->timestamp('executed_at')->nullable();
                $table->timestamp('verified_at')->nullable();
                $table->timestamp('expires_at');
                $table->text('failure_reason')->nullable();
                $table->json('history_events_json')->nullable();
                $table->timestamps();

                $table->foreign('rollback_of_proposal_id', 'mcp_cprop_rollback_fk')
                    ->references('id')
                    ->on('mcp_content_proposals')
                    ->nullOnDelete();

                $table->index(['client_id', 'status'], 'mcp_cprop_client_status_idx');
                $table->unique(['client_id', 'idempotency_key'], 'mcp_cprop_client_idem_uniq');
                $table->index(['client_id', 'sku', 'store_code'], 'mcp_cprop_client_sku_st_idx');
                $table->index(['status', 'expires_at'], 'mcp_cprop_status_exp_idx');
            });
        }

        $this->seedWriteGovernancePermissionsAndRoles();
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_content_proposals');

        if (Schema::hasTable('clients')) {
            $cols = array_values(array_filter(
                ['mcp_writes_enabled', 'mcp_writes_disabled_at', 'mcp_writes_disabled_reason'],
                static fn (string $c): bool => Schema::hasColumn('clients', $c),
            ));

            if ($cols !== []) {
                Schema::table('clients', function (Blueprint $table) use ($cols): void {
                    $table->dropColumn($cols);
                });
            }
        }
    }

    private function seedWriteGovernancePermissionsAndRoles(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles') || ! Schema::hasTable('permission_role')) {
            return;
        }

        $actions = ['content_propose', 'content_review', 'content_approve', 'content_publish'];
        $permIds = [];
        foreach ($actions as $action) {
            $name = "mcp.{$action}";
            $perm = Permission::firstOrCreate(
                ['name' => $name],
                ['description' => "Allows {$action} on mcp"],
            );
            $permIds[$name] = $perm->id;
        }

        $catalogRead = Permission::query()->where('name', 'mcp.catalog_read')->first();
        $configView = Permission::query()->where('name', 'mcp.config_view')->first();

        // Opt-in dedicated roles only; NEVER auto-grant propose/approve/publish to existing roles.
        $optInRoles = [
            Role::ROLE_MCP_CONTENT_PROPOSER => array_values(array_filter([
                $catalogRead?->id,
                $configView?->id,
                $permIds['mcp.content_propose'],
                $permIds['mcp.content_review'],
            ])),
            Role::ROLE_MCP_CONTENT_REVIEWER => [
                $permIds['mcp.content_review'],
            ],
            Role::ROLE_MCP_CONTENT_APPROVER => [
                $permIds['mcp.content_review'],
                $permIds['mcp.content_approve'],
            ],
            Role::ROLE_MCP_CONTENT_PUBLISHER => [
                $permIds['mcp.content_review'],
                $permIds['mcp.content_publish'],
            ],
        ];

        foreach ($optInRoles as $roleName => $ids) {
            $role = Role::firstOrCreate(
                ['name' => $roleName],
                ['description' => "Opt-in MCP Phase 3 role: {$roleName}"],
            );
            $role->permissions()->syncWithoutDetaching($ids);
        }

        // Grant read-only audit review visibility (mcp.content_review ONLY) to super_admin.
        foreach ([Role::ROLE_SUPER_ADMIN, 'Super Admin'] as $saName) {
            $saRole = Role::query()->where('name', $saName)->first();
            if ($saRole) {
                $saRole->permissions()->syncWithoutDetaching([$permIds['mcp.content_review']]);
            }
        }
    }
};
