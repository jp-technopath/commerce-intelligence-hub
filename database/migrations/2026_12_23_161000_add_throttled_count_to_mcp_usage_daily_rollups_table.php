<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mcp_usage_daily_rollups') && ! Schema::hasColumn('mcp_usage_daily_rollups', 'throttled_count')) {
            Schema::table('mcp_usage_daily_rollups', function (Blueprint $table): void {
                $table->unsignedInteger('throttled_count')->default(0)->after('error_count');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('mcp_usage_daily_rollups') && Schema::hasColumn('mcp_usage_daily_rollups', 'throttled_count')) {
            Schema::table('mcp_usage_daily_rollups', function (Blueprint $table): void {
                $table->dropColumn('throttled_count');
            });
        }
    }
};
