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

        if (! Schema::hasColumn('clients', 'mcp_pilot_approved')) {
            Schema::table('clients', function (Blueprint $table): void {
                $table->boolean('mcp_pilot_approved')->default(false)->after('mcp_enabled');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('clients') && Schema::hasColumn('clients', 'mcp_pilot_approved')) {
            Schema::table('clients', function (Blueprint $table): void {
                $table->dropColumn('mcp_pilot_approved');
            });
        }
    }
};
