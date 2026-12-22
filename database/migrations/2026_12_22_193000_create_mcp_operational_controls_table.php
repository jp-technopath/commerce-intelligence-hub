<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mcp_operational_controls')) {
            return;
        }

        Schema::create('mcp_operational_controls', function (Blueprint $table): void {
            $table->string('control_key', 64)->primary();
            $table->boolean('is_enabled')->default(false);
            $table->unsignedBigInteger('allowed_client_id')->nullable();
            $table->string('allowed_proposal_uuid', 64)->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedBigInteger('updated_by_user_id')->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_operational_controls');
    }
};
