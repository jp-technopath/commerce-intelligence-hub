<?php

namespace App\Jobs\Security;

use App\Models\Integration;
use App\Services\Intelligence\AccountFindingIdentityAcceptanceValidator;
use App\Services\Intelligence\CanonicalCustomerIdentityDisplayService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class VerifyIntegrationOwnershipJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;
    public int $timeout = 60;

    public const CACHE_KEY = 'forge:integration_ownership_audit';

    public function __construct(
        public readonly string $auditId
    ) {
        $this->onQueue('default');
    }

    public function handle(): void
    {
        $crossTenantTotal = (int) DB::table('commerce_orders as o')
            ->join('integrations as i', 'i.id', '=', 'o.integration_id')
            ->whereColumn('o.client_id', '!=', 'i.client_id')
            ->count();

        $integrations = Integration::with('client:id,name,status,platform_type,is_internal')
            ->whereIn('integration_type', ['adobe_commerce', 'magento', 'shopify'])
            ->orderBy('id')
            ->get();

        $rows = [];
        foreach ($integrations as $integration) {
            $creds = $integration->credentials_json;
            $urlCandidate = $creds['base_url']
                ?? $creds['store_url']
                ?? $creds['api_url']
                ?? $creds['url']
                ?? $creds['host']
                ?? null;

            $endpointHost = null;
            if (is_string($urlCandidate) && trim($urlCandidate) !== '') {
                $candidate = trim($urlCandidate);
                if (! str_contains($candidate, '://')) {
                    $candidate = 'https://' . $candidate;
                }
                $parsed = parse_url($candidate, PHP_URL_HOST);
                $endpointHost = is_string($parsed) && $parsed !== '' ? strtolower($parsed) : null;
            }

            $orderStats = DB::table('commerce_orders')
                ->where('integration_id', $integration->id)
                ->selectRaw('COUNT(*) as total_orders, SUM(CASE WHEN is_valid = 1 THEN 1 ELSE 0 END) as valid_orders, MIN(order_date) as min_order_date, MAX(order_date) as max_order_date, SUM(CASE WHEN client_id != ? THEN 1 ELSE 0 END) as cross_tenant_orders', [$integration->client_id])
                ->first();

            $latestSync = DB::table('sync_logs')
                ->where('integration_id', $integration->id)
                ->orderByDesc('id')
                ->first(['id', 'status', 'started_at', 'completed_at']);

            $rows[] = [
                'integration_id'         => $integration->id,
                'client_id'              => $integration->client_id,
                'client_name'            => $integration->client?->name,
                'integration_type'       => $integration->integration_type?->value ?? (string) $integration->integration_type,
                'status'                 => $integration->status?->value ?? (string) $integration->status,
                'credentials_decrypted'  => ! empty($creds),
                'credential_key_names'   => array_values(array_map('strval', array_keys($creds))),
                'endpoint_host'          => $endpointHost,
                'store_code'             => $creds['store_code'] ?? ($integration->settings_json['store_code'] ?? null),
                'total_orders'           => (int) ($orderStats->total_orders ?? 0),
                'valid_orders'           => (int) ($orderStats->valid_orders ?? 0),
                'min_order_date'         => $orderStats->min_order_date,
                'max_order_date'         => $orderStats->max_order_date,
                'cross_tenant_orders'    => (int) ($orderStats->cross_tenant_orders ?? 0),
                'latest_sync_log_id'     => $latestSync?->id,
                'latest_sync_status'     => $latestSync?->status,
                'latest_sync_completed'  => $latestSync?->completed_at,
            ];
        }

        $identityAcceptance = app(AccountFindingIdentityAcceptanceValidator::class)->validateOpenPortfolio();

        $payload = [
            'audit_id'                                     => $this->auditId,
            'verified_at'                                  => now()->toIso8601String(),
            'status'                                       => $crossTenantTotal === 0 ? 'verified_clean' : 'cross_tenant_mismatch_detected',
            'cross_tenant_order_mismatches'                => $crossTenantTotal,
            'opportunity_execution_enabled'                => (bool) config('intelligence.opportunity_execution.enabled', true),
            'opportunity_publish_new_candidates_effective' => (bool) config('intelligence.opportunity_execution.publish_new_candidates', false),
            'opportunity_run_time_utc'                     => (string) config('intelligence.opportunity_execution.run_time', '02:15'),
            'identity_display_resolver_deployed'           => class_exists(CanonicalCustomerIdentityDisplayService::class),
            'identity_acceptance_validator_deployed'       => true,
            'business_objective_evaluator_deployed'        => class_exists(\App\Services\Intelligence\BusinessObjectiveEvaluator::class),
            'objective_overlap_dp_deployed'                => method_exists(\App\Services\Intelligence\ObjectiveOverlapResolver::class, 'computeNonAdditiveSummary'),
            'account_identity_acceptance'                  => $identityAcceptance,
            'integrations'                                 => $rows,
        ];

        Cache::put(self::CACHE_KEY, $payload, now()->addMinutes(30));

        Log::info('VerifyIntegrationOwnershipJob: live endpoint ownership audit complete', [
            'audit_id'                      => $this->auditId,
            'cross_tenant_order_mismatches' => $crossTenantTotal,
            'integration_count'             => count($rows),
        ]);
    }
}
