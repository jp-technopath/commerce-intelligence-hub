<?php

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Models\Client;
use App\Models\McpUsageDailyRollup;
use App\Models\User;
use App\Services\Mcp\McpUsageTracker;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class McpMysqlCompatibilityAndSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_phase2_schema_columns_exist_across_supported_drivers(): void
    {
        $this->assertTrue(Schema::hasColumns('integrations', [
            'id', 'client_id', 'integration_type', 'status', 'credentials_json', 'settings_json', 'monitoring_config', 'last_sync_at', 'updated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('clients', [
            'id', 'name', 'slug', 'status', 'mcp_enabled', 'mcp_disabled_at', 'mcp_disabled_reason', 'business_context', 'business_profile_json',
        ]));

        $this->assertTrue(Schema::hasColumns('client_mcp_configurations', [
            'id', 'client_id', 'version', 'schema_version', 'status', 'knowledge_json', 'rules_json', 'policy_json',
            'config_hash', 'change_summary', 'previous_active_version', 'created_by', 'activated_by', 'activated_at',
        ]));

        $this->assertTrue(Schema::hasColumns('mcp_audit_logs', [
            'id', 'correlation_id', 'client_id', 'user_id', 'event_type', 'traffic_category', 'jsonrpc_method', 'tool_name',
            'status', 'http_status', 'duration_ms', 'request_bytes', 'response_bytes', 'outbound_api_calls', 'cache_hits', 'cache_misses',
        ]));

        $this->assertTrue(Schema::hasColumns('mcp_usage_daily_rollups', [
            'id', 'usage_date', 'client_id', 'user_id', 'tool_name', 'traffic_category', 'invocation_count', 'success_count',
            'error_count', 'total_duration_ms', 'total_request_bytes', 'total_response_bytes', 'outbound_api_calls', 'cache_hits', 'cache_misses', 'last_invoked_at',
        ]));
    }

    public function test_usage_tracker_isolates_rows_splits_categories_and_reconciles(): void
    {
        $this->seed(RolesAndPermissionsSeeder::class);

        $client = Client::create([
            'name' => 'Schema Client',
            'slug' => 'schema-client',
            'status' => ClientStatus::Active->value,
        ]);
        $user = User::factory()->create();
        $tracker = app(McpUsageTracker::class);

        $tracker->recordMcpCall($client, $user, 'oa-1', 't-1', 'initialize', null, true, 200, 12, 100, 200);
        $tracker->recordMcpCall($client, $user, 'oa-1', 't-1', 'tools/list', null, true, 200, 15, 110, 800);
        $tracker->recordMcpCall($client, $user, 'oa-1', 't-1', 'tools/call', 'ping', true, 200, 5, 60, 80);
        $tracker->recordMcpCall($client, $user, 'oa-1', 't-1', 'tools/call', 'search_products', true, 200, 40, 140, 1200, [], null, null, null, 1, 0, 1);
        $tracker->recordMcpCall($client, $user, 'oa-1', 't-1', 'tools/call', 'search_products', true, 200, 4, 140, 1200, [], null, null, null, 0, 1, 0);

        $summary = $tracker->summarizeForClient($client, 30);
        $this->assertSame(3, $summary['total_invocations']);
        $this->assertSame(2, $summary['consumable_tools']['commerce_invocations']);
        $this->assertSame(1, $summary['consumable_tools']['diagnostic_invocations']);
        $this->assertSame(2, $summary['protocol_traffic']['invocations']);
        $this->assertSame(1, $summary['upstream_api']['outbound_api_calls']);
        $this->assertSame(1, $summary['upstream_api']['cache_hits']);
        $this->assertSame(1, $summary['upstream_api']['cache_misses']);

        $this->assertDatabaseHas('mcp_usage_daily_rollups', [
            'client_id' => $client->id,
            'tool_name' => 'ping',
            'traffic_category' => 'diagnostic_tool',
            'invocation_count' => 1,
        ]);
        $this->assertDatabaseHas('mcp_usage_daily_rollups', [
            'client_id' => $client->id,
            'tool_name' => 'search_products',
            'traffic_category' => 'commerce_tool',
            'invocation_count' => 2,
            'outbound_api_calls' => 1,
            'cache_hits' => 1,
            'cache_misses' => 1,
        ]);

        // Simulate rollup corruption and verify deterministic reconciliation restores exact telemetry split.
        McpUsageDailyRollup::query()->update(['invocation_count' => 777, 'outbound_api_calls' => 999]);
        $tracker->reconcileRollupsFromAuditLogs($client);

        $reconciledSummary = $tracker->summarizeForClient($client, 30);
        $this->assertSame(3, $reconciledSummary['total_invocations']);
        $this->assertSame(2, $reconciledSummary['protocol_traffic']['invocations']);
        $this->assertSame(1, $reconciledSummary['upstream_api']['outbound_api_calls']);
        $this->assertSame(1, $reconciledSummary['upstream_api']['cache_hits']);
        $this->assertSame(1, $reconciledSummary['upstream_api']['cache_misses']);
    }
}
