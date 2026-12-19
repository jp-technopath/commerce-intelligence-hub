<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('mcp_audit_logs')) {
            Schema::create('mcp_audit_logs', function (Blueprint $table): void {
                $table->id();
                $table->string('correlation_id', 64)->index();
                $table->foreignId('client_id')->nullable()->constrained('clients')->nullOnDelete();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('oauth_client_id', 100)->nullable()->index();
                $table->string('token_id', 100)->nullable()->index();
                $table->string('event_type', 64)->index();
                $table->string('jsonrpc_method', 64)->nullable();
                $table->string('tool_name', 100)->nullable()->index();
                $table->string('status', 32)->index();
                $table->unsignedSmallInteger('http_status')->default(200);
                $table->unsignedInteger('duration_ms')->default(0);
                $table->unsignedInteger('request_bytes')->default(0);
                $table->unsignedInteger('response_bytes')->default(0);
                $table->json('redacted_params_json')->nullable();
                $table->string('error_code', 64)->nullable();
                $table->string('ip_address', 45)->nullable();
                $table->timestamps();

                $table->index(['client_id', 'created_at']);
            });
        }

        if (! Schema::hasTable('mcp_usage_daily_rollups')) {
            Schema::create('mcp_usage_daily_rollups', function (Blueprint $table): void {
                $table->id();
                $table->date('usage_date');
                $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->string('tool_name', 100);
                $table->unsignedBigInteger('invocation_count')->default(0);
                $table->unsignedBigInteger('success_count')->default(0);
                $table->unsignedBigInteger('error_count')->default(0);
                $table->unsignedBigInteger('total_duration_ms')->default(0);
                $table->unsignedBigInteger('total_request_bytes')->default(0);
                $table->unsignedBigInteger('total_response_bytes')->default(0);
                $table->timestamp('last_invoked_at')->nullable();
                $table->timestamps();

                $table->unique(['usage_date', 'client_id', 'user_id', 'tool_name'], 'mcp_usage_daily_unique');
                $table->index(['client_id', 'usage_date']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_usage_daily_rollups');
        Schema::dropIfExists('mcp_audit_logs');
    }
};
