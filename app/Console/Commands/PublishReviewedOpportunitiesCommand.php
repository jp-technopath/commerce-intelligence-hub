<?php

namespace App\Console\Commands;

use App\Enums\ClientStatus;
use App\Enums\FindingStatus;
use App\Models\Client;
use App\Models\Finding;
use App\Services\Intelligence\AccountFindingIdentityAcceptanceValidator;
use App\Services\Intelligence\BusinessOpportunityEngine;
use App\Support\CommerceCurrency;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PublishReviewedOpportunitiesCommand extends Command
{
    protected $signature = 'forge:publish-reviewed-opportunities
                            {--client=* : Optional specific client IDs to evaluate/publish}
                            {--manifest= : Path to JSON manifest of reviewed and approved candidate fingerprints/episodes}
                            {--apply : Publish newly qualifying reviewed opportunities into FindingStatus::New (requires --confirm-reviewed)}
                            {--confirm-reviewed : Explicit confirmation flag required before persisting any new findings}
                            {--format=table : Output format (table or json)}';

    protected $description = 'Controlled preview and idempotent publication of reviewed B2B opportunity candidates into New status without auto-approval, assignment, or Jira outreach';

    public function handle(BusinessOpportunityEngine $engine): int
    {
        $apply = (bool) $this->option('apply');
        $confirmReviewed = (bool) $this->option('confirm-reviewed');
        $manifestPath = $this->option('manifest') ? (string) $this->option('manifest') : null;
        $format = strtolower((string) ($this->option('format') ?: 'table'));

        if ($apply && ! $confirmReviewed) {
            $this->error('Refusing --apply without explicit --confirm-reviewed authorization flag.');
            return self::FAILURE;
        }

        $approvedFingerprints = null;
        if ($manifestPath !== null && $manifestPath !== '') {
            if (! is_file($manifestPath)) {
                $this->error("Approved manifest file not found: {$manifestPath}");
                return self::FAILURE;
            }
            $decoded = json_decode((string) file_get_contents($manifestPath), true);
            if (! is_array($decoded)) {
                $this->error("Malformed JSON in manifest file: {$manifestPath}");
                return self::FAILURE;
            }
            $entries = $decoded['approved_candidates'] ?? $decoded;
            if (! is_array($entries)) {
                $this->error("Manifest file must contain an array of approved candidates.");
                return self::FAILURE;
            }
            $approvedFingerprints = [];
            foreach ($entries as $entry) {
                if (is_array($entry) && ! empty($entry['fingerprint'])) {
                    $approvedFingerprints[(string) $entry['fingerprint']] = $entry;
                }
            }
        }

        $requestedIds = array_values(array_filter(array_map('intval', (array) $this->option('client'))));

        $query = Client::query()
            ->where('is_internal', false)
            ->where('status', ClientStatus::Active->value)
            ->orderBy('id');

        if (! empty($requestedIds)) {
            $query->whereIn('id', $requestedIds);
        }

        $clients = $query->get();
        if ($clients->isEmpty()) {
            $this->warn('No matching active external clients found.');
            return self::SUCCESS;
        }

        $clientIds = $clients->pluck('id')->all();

        // Fail closed if any cross-tenant order ownership anomaly exists for target clients
        $crossTenantCount = (int) DB::table('commerce_orders as o')
            ->join('integrations as i', 'i.id', '=', 'o.integration_id')
            ->whereIn('o.client_id', $clientIds)
            ->whereColumn('o.client_id', '!=', 'i.client_id')
            ->count();

        if ($crossTenantCount > 0) {
            $this->error("Aborting: detected {$crossTenantCount} cross-tenant commerce_orders mismatch(es).");
            return self::FAILURE;
        }

        $beforeTotalFindings = (int) DB::table('findings')->count();
        $beforeOpenByClientPillar = $this->snapshotOpenPillarCounts($clientIds);

        $clientReports = [];
        $candidateRows = [];
        $heldCandidates = [];
        $totalNew = 0;
        $totalCreated = 0;

        foreach ($clients as $client) {
            if ($apply) {
                $eval = $engine->evaluateClient($client, false, [
                    'respect_frequency'      => false,
                    'enforce_sync_freshness' => false,
                    'publish_new_candidates' => true,
                    'approved_fingerprints'  => $approvedFingerprints,
                    'record_execution_log'   => false,
                    'execution_mode'         => 'live_controlled_publication',
                ]);
            } else {
                $eval = $engine->evaluateClient($client, true, [
                    'respect_frequency'      => false,
                    'enforce_sync_freshness' => false,
                    'publish_new_candidates' => false,
                    'approved_fingerprints'  => $approvedFingerprints,
                    'record_execution_log'   => false,
                ]);
            }

            foreach ($eval['held_candidates'] ?? [] as $held) {
                $held['client_name'] = $client->name;
                $heldCandidates[] = $held;
            }

            $newForClient = 0;
            $createdForClient = (int) ($eval['created_count'] ?? 0);

            foreach ($eval['findings'] ?? [] as $item) {
                if (($item['publication_state'] ?? null) === 'held_validation_exclusion') {
                    continue;
                }
                if ($apply && empty($item['created_id'])) {
                    continue;
                }

                $newForClient++;
                $evidence = is_array($item['evidence'] ?? null) ? $item['evidence'] : [];
                $canonicalId = (string) ($item['canonical_account_id'] ?? ($evidence['canonical_account_id'] ?? ''));
                $currency = CommerceCurrency::resolveForClient($client->id, $evidence);

                $candidateRows[] = [
                    'client_id'                  => $client->id,
                    'client_name'                => $client->name,
                    'currency'                   => $currency,
                    'detector_key'               => (string) ($item['detector_key'] ?? ''),
                    'finding_pillar'             => (string) ($item['finding_pillar'] ?? ($item['pillar'] ?? '')),
                    'canonical_account_id'       => $canonicalId,
                    'account_hash_prefix'        => substr((string) ($item['account_identity_hash'] ?? ''), 0, 12),
                    'fingerprint'                => (string) ($item['fingerprint'] ?? ''),
                    'severity'                   => (string) ($item['severity'] ?? ''),
                    'confidence_score'           => $item['confidence_score'] ?? null,
                    'priority_score'             => $item['priority_score'] ?? null,
                    'estimated_revenue_impact'   => round((float) ($item['estimated_revenue_impact'] ?? 0.0), 2),
                    'impact_nature'              => (string) ($item['impact_nature'] ?? ''),
                    'has_product_level_evidence' => $evidence['has_product_level_evidence'] ?? null,
                    'cadence_basis'              => $evidence['cadence_basis'] ?? null,
                    'valid_order_count'          => $evidence['valid_order_count'] ?? null,
                    'latest_order_at'            => $evidence['latest_order_at'] ?? null,
                    'days_since_last_order'      => $evidence['days_since_last_order'] ?? ($evidence['days_dormant'] ?? null),
                    'created_finding_id'         => $item['created_id'] ?? null,
                    'publication_state'          => $item['publication_state'] ?? ($apply ? 'persisted' : 'preview_only'),
                ];
            }

            $totalNew += $newForClient;
            $totalCreated += $apply ? $createdForClient : 0;

            $clientReports[] = [
                'client_id'                  => $client->id,
                'client_name'                => $client->name,
                'currency'                   => CommerceCurrency::resolveForClient($client->id),
                'status'                     => $eval['status'] ?? 'unknown',
                'verified_coverage_days'     => $eval['historical_coverage']['verified_coverage_days'] ?? null,
                'coverage_method'            => $eval['historical_coverage']['coverage_method'] ?? null,
                'existing_qualifying_count'  => (int) ($eval['existing_qualifying_count'] ?? 0),
                'newly_qualifying_count'     => $newForClient,
                'created_count'              => $apply ? $createdForClient : 0,
                'held_count'                 => count($eval['held_candidates'] ?? []),
                'suppressed_count'           => (int) ($eval['suppressed_count'] ?? 0),
            ];
        }

        // Verify post-state safely
        $afterTotalFindings = (int) DB::table('findings')->count();
        $actualAfterByClientPillar = $this->snapshotOpenPillarCounts($clientIds);
        $projectedAfterByClientPillar = $beforeOpenByClientPillar;

        foreach ($candidateRows as $row) {
            $cid = (string) $row['client_id'];
            $pillar = $row['finding_pillar'] ?: 'growth_acquisition';
            $projectedAfterByClientPillar[$cid][$pillar] = ($projectedAfterByClientPillar[$cid][$pillar] ?? 0) + 1;
        }

        // Guard assertion on created rows when --apply executed
        $createdIds = array_values(array_filter(array_column($candidateRows, 'created_finding_id')));
        $guardViolations = 0;
        if ($apply && ! empty($createdIds)) {
            $guardViolations = (int) Finding::whereIn('id', $createdIds)
                ->where(function ($q) {
                    $q->where('status', '!=', FindingStatus::New->value)
                        ->orWhereNotNull('approved_by_user_id')
                        ->orWhereNotNull('responsible_user_id')
                        ->orWhereNotNull('pm_work_item_id');
                })
                ->count();
        }

        // Permanent Customer Identification & Source Traceability Acceptance Gate
        $identityValidator = app(AccountFindingIdentityAcceptanceValidator::class);
        $createdIdentityReport = ($apply && ! empty($createdIds))
            ? $identityValidator->validateFindings($createdIds)
            : null;
        $portfolioIdentityReport = $identityValidator->validateOpenPortfolio($clientIds);
        if ($apply && $createdIdentityReport && ! $createdIdentityReport['passed']) {
            $guardViolations += (int) ($createdIdentityReport['violations_count'] ?? 1);
        }

        $receiptPath = null;
        if ($apply) {
            $receiptDir = storage_path('app/private/publication-receipts');
            if (! is_dir($receiptDir)) {
                mkdir($receiptDir, 0700, true);
            } else {
                @chmod($receiptDir, 0700);
            }
            $receiptPath = $receiptDir . '/publication_' . now()->format('Ymd_His') . '.json';
            file_put_contents($receiptPath, json_encode([
                'executed_at'           => now()->toIso8601String(),
                'manifest_path'         => $manifestPath,
                'before_total_findings' => $beforeTotalFindings,
                'after_total_findings'  => $afterTotalFindings,
                'created_count'         => $totalCreated,
                'held_count'            => count($heldCandidates),
                'guard_violations'      => $guardViolations,
                'identity_acceptance'   => [
                    'created'        => $createdIdentityReport,
                    'open_portfolio' => $portfolioIdentityReport,
                ],
                'clients'               => $clientReports,
                'held_candidates'       => $heldCandidates,
                'created_findings'      => $candidateRows,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            @chmod($receiptPath, 0600);
        }

        $payload = [
            'mode'                           => $apply ? 'apply' : 'preview',
            'manifest_path'                  => $manifestPath,
            'evaluated_at'                   => now()->toIso8601String(),
            'cross_tenant_order_mismatches'  => $crossTenantCount,
            'before_total_findings'          => $beforeTotalFindings,
            'after_total_findings'           => $afterTotalFindings,
            'newly_qualifying_total'         => $totalNew,
            'created_total'                  => $totalCreated,
            'held_total'                     => count($heldCandidates),
            'guard_violations'               => $guardViolations,
            'identity_acceptance'            => [
                'created'        => $createdIdentityReport,
                'open_portfolio' => $portfolioIdentityReport,
            ],
            'receipt_path'                   => $receiptPath,
            'before_open_by_client_pillar'   => $beforeOpenByClientPillar,
            'after_open_by_client_pillar'    => $apply ? $actualAfterByClientPillar : $projectedAfterByClientPillar,
            'clients'                        => $clientReports,
            'held_candidates'                => $heldCandidates,
            'candidates'                     => $candidateRows,
        ];

        if ($format === 'json') {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info('Mode: ' . strtoupper($payload['mode']) . " | Before findings: {$beforeTotalFindings} | After findings: {$afterTotalFindings}");
            $this->table(
                ['Client ID', 'Client', 'Status', 'Verified Days', 'Method', 'Existing', 'Newly Qual.', 'Created', 'Suppressed'],
                array_map(fn ($r) => [
                    $r['client_id'],
                    $r['client_name'],
                    $r['status'],
                    $r['verified_coverage_days'] ?? 'n/a',
                    $r['coverage_method'] ?? 'n/a',
                    $r['existing_qualifying_count'],
                    $r['newly_qualifying_count'],
                    $r['created_count'],
                    $r['suppressed_count'],
                ], $clientReports)
            );
            $this->info("Total candidates: {$totalNew} | Persisted: {$totalCreated} | Guard violations: {$guardViolations}");
        }

        return $guardViolations === 0 ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array<int, int>  $clientIds
     * @return array<string, array<string, int>>
     */
    private function snapshotOpenPillarCounts(array $clientIds): array
    {
        $rows = DB::table('findings')
            ->whereIn('client_id', $clientIds)
            ->whereIn('status', FindingStatus::openValues())
            ->selectRaw('client_id, finding_pillar, COUNT(*) as cnt')
            ->groupBy('client_id', 'finding_pillar')
            ->get();

        $out = [];
        foreach ($clientIds as $cid) {
            $out[(string) $cid] = [];
        }
        foreach ($rows as $row) {
            $out[(string) $row->client_id][(string) $row->finding_pillar] = (int) $row->cnt;
        }

        return $out;
    }
}
