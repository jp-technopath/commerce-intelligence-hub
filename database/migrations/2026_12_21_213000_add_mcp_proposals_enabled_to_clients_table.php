<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('clients')) {
            return;
        }

        Schema::table('clients', function (Blueprint $table): void {
            if (! Schema::hasColumn('clients', 'mcp_proposals_enabled')) {
                $table->boolean('mcp_proposals_enabled')->default(false)->after('mcp_pilot_approved');
            }
            if (! Schema::hasColumn('clients', 'mcp_proposals_disabled_at')) {
                $table->timestamp('mcp_proposals_disabled_at')->nullable()->after('mcp_proposals_enabled');
            }
            if (! Schema::hasColumn('clients', 'mcp_proposals_disabled_reason')) {
                $table->string('mcp_proposals_disabled_reason', 255)->nullable()->after('mcp_proposals_disabled_at');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('clients')) {
            return;
        }

        $dropColumns = array_values(array_filter(
            ['mcp_proposals_enabled', 'mcp_proposals_disabled_at', 'mcp_proposals_disabled_reason'],
            static fn (string $col): bool => Schema::hasColumn('clients', $col),
        ));

        if ($dropColumns !== []) {
            Schema::table('clients', function (Blueprint $table) use ($dropColumns): void {
                $table->dropColumn($dropColumns);
            });
        }
    }
};
