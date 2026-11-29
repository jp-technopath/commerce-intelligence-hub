<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('detector_execution_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('client_id')->constrained('clients')->cascadeOnDelete();
            $table->string('detector_key', 120)->index();
            $table->string('detector_group', 50)->default('business_opportunity');
            $table->string('execution_mode', 20)->default('live');
            $table->string('evaluation_frequency', 20)->default('daily');
            $table->string('status', 20)->default('success');
            $table->string('skip_reason', 255)->nullable();
            $table->text('error_message')->nullable();
            $table->unsignedInteger('qualifying_count')->default(0);
            $table->unsignedInteger('suppressed_count')->default(0);
            $table->unsignedInteger('persisted_count')->default(0);
            $table->unsignedInteger('updated_existing_count')->default(0);
            $table->unsignedInteger('dequalified_count')->default(0);
            $table->unsignedBigInteger('source_sync_log_id')->nullable();
            $table->unsignedInteger('verified_coverage_days')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('next_due_at')->nullable();
            $table->json('metadata_json')->nullable();
            $table->timestamps();

            $table->index(['client_id', 'detector_key', 'execution_mode', 'completed_at'], 'det_exec_client_key_mode_comp_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('detector_execution_logs');
    }
};
