<?php

declare(strict_types=1);

namespace App\Services\Mcp\Commerce;

use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\CustomerAttentionItem;
use App\Models\Integration;
use App\Models\McpContentProposal;
use App\Models\User;
use App\Services\ApprovalService;
use App\Services\Connectors\Magento\Exceptions\MagentoCredentialPolicyException;
use App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException;
use App\Services\Connectors\Magento\MagentoAttributeScopeVerifier;
use App\Services\Mcp\Commerce\Magento\MagentoCatalogReadService;
use App\Services\Mcp\Commerce\Magento\MagentoProductContentWriteExecutor;
use App\Services\Mcp\McpAuthorizationService;
use App\Services\Mcp\McpCustomerContextService;
use App\Services\Mcp\McpUsageTracker;
use App\Services\Mcp\Rules\McpCatalogRuleValidator;
use App\Services\Mcp\Rules\McpContentProposalValidator;
use App\Services\Security\ClientScopeContext;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Orchestrates the complete Phase 3 controlled product content workflow:
 *   propose -> human review/approval -> live preflight & publish -> read-back verify -> rollback
 */
class McpContentProposalService
{
    public function __construct(
        protected McpAuthorizationService $authorization,
        protected McpCustomerContextService $contextService,
        protected McpCatalogRuleValidator $ruleValidator,
        protected McpContentProposalValidator $proposalValidator,
        protected MagentoCatalogReadService $catalogReader,
        protected MagentoProductContentWriteExecutor $writeExecutor,
        protected McpUsageTracker $usageTracker,
    ) {
    }

    /**
     * Create (or dry-run preview) a product content update proposal.
     *
     * @param  array<string, mixed>  $proposedFields
     * @return array<string, mixed>
     */
    public function propose(
        Client $client,
        User $proposer,
        string $sku,
        ?string $storeCode,
        array $proposedFields,
        ?string $rationale = null,
        bool $dryRun = false,
        ?string $idempotencyKey = null,
        ?string $oauthClientId = null,
    ): array {
        $this->assertProposalCreateGates($client, $proposer);

        $ctx = $this->contextService->resolveForClient($client);
        $rules = is_array($ctx['rules'] ?? null) ? $ctx['rules'] : [];
        $policy = is_array($ctx['policy'] ?? null) ? $ctx['policy'] : [];

        $effectiveStore = $this->contextService->resolveWritableStoreCode($client, $storeCode);
        $cleanSku = trim($sku);
        if ($cleanSku === '') {
            throw new MagentoPolicyViolationException('Target SKU is required.');
        }

        // Idempotent replay check before firing duplicate outbound calls.
        $cleanIdempotency = $idempotencyKey !== null && trim($idempotencyKey) !== ''
            ? mb_substr(trim($idempotencyKey), 0, 128)
            : null;
        if (! $dryRun && $cleanIdempotency !== null) {
            $existing = McpContentProposal::query()
                ->forClient($client->id)
                ->where('idempotency_key', $cleanIdempotency)
                ->first();

            if ($existing instanceof McpContentProposal) {
                return $this->formatProposalPayload($existing, idempotentReplay: true);
            }
        }

        $integration = $this->resolveAdobeCommerceIntegration($client);
        $reader = $this->catalogReader->forIntegration($integration);

        [$rawStore, $rawGlobal] = ClientScopeContext::forClient($client, static fn (): array => [
            $reader->fetchRawProductUncached($client, $effectiveStore, $cleanSku),
            $reader->fetchRawProductUncached($client, 'all', $cleanSku),
        ]);

        $productId = (int) ($rawStore['id'] ?? $rawGlobal['id'] ?? 0);
        if ($productId <= 0) {
            throw new MagentoPolicyViolationException("Product SKU [{$cleanSku}] was not found in Adobe Commerce.");
        }

        $validation = $this->proposalValidator->validate(
            $proposedFields,
            $rawStore,
            $rawGlobal,
            $rules,
            $policy,
            $effectiveStore,
        );

        $beforeFields = $this->proposalValidator->extractFields($rawStore);
        $beforeFields['_global_values'] = $this->proposalValidator->extractFields($rawGlobal);
        $baselineFingerprint = $this->writeExecutor->computeBaselineFingerprint($rawStore, $rawGlobal, $effectiveStore);

        if (! $validation['valid']) {
            return [
                'created' => false,
                'dry_run' => $dryRun,
                'status' => 'validation_failed',
                'client_slug' => $client->slug,
                'sku' => (string) ($rawStore['sku'] ?? $cleanSku),
                'store_code' => $effectiveStore,
                'validation' => $validation,
                'before_values' => $this->filterBeforeValuesForDiff($beforeFields, $validation['changed_fields']),
                'proposed_values' => $validation['sanitized_proposed_values'],
            ];
        }

        // Reject no-op proposals cleanly.
        $hasActualDiff = false;
        foreach ($validation['sanitized_proposed_values'] as $field => $newVal) {
            if (($beforeFields[$field] ?? null) !== $newVal) {
                $hasActualDiff = true;
                break;
            }
        }
        if (! $hasActualDiff) {
            return [
                'created' => false,
                'dry_run' => $dryRun,
                'status' => 'no_changes_detected',
                'client_slug' => $client->slug,
                'sku' => (string) ($rawStore['sku'] ?? $cleanSku),
                'store_code' => $effectiveStore,
                'message' => 'Proposed values already match the current Magento storefront values.',
            ];
        }

        $ttlHours = max(1, (int) ($policy['proposal_ttl_hours'] ?? config('mcp.proposals.default_ttl_hours', 72)));
        $expiresAt = now()->addHours($ttlHours);
        $cleanRationale = $rationale !== null ? mb_substr(trim((string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', $rationale)), 0, 2000) : null;

        // Inspect attribute & storefront scope read-only using MODE_MCP_READ before persisting/returning proposal.
        // Note: inspectForProposal surfaces global/website scope warnings to reviewers while publish() enforces verifyForWrite() fail-closed.
        $attributeScopeSnapshot = ClientScopeContext::forClient(
            $client,
            fn (): array => (new MagentoAttributeScopeVerifier())->inspectForProposal(
                $client,
                $integration,
                $effectiveStore,
                $validation['changed_fields'],
                array_values(array_map('strval', (array) ($policy['writable_store_views'] ?? []))),
            ),
        );

        if (! empty($attributeScopeSnapshot['scope_warnings'])) {
            $validation['warnings'] = array_values(array_merge(
                is_array($validation['warnings'] ?? null) ? $validation['warnings'] : [],
                $attributeScopeSnapshot['scope_warnings'],
            ));
        }

        if ($dryRun) {
            return [
                'created' => false,
                'dry_run' => true,
                'status' => 'dry_run_valid',
                'client_slug' => $client->slug,
                'sku' => (string) ($rawStore['sku'] ?? $cleanSku),
                'magento_product_id' => $productId,
                'store_code' => $effectiveStore,
                'configuration_version' => $ctx['configuration_version'],
                'config_hash' => $ctx['config_hash'],
                'customer_intelligence_fingerprint' => $ctx['customer_intelligence_fingerprint'] ?? null,
                'baseline_fingerprint' => $baselineFingerprint,
                'before_and_after' => $this->buildDiffSummary($beforeFields, $validation['sanitized_proposed_values']),
                'validation' => $validation,
                'attribute_scope_snapshot' => $attributeScopeSnapshot,
                'expires_at' => $expiresAt->toIso8601String(),
            ];
        }

        $proposal = DB::transaction(function () use (
            $client,
            $integration,
            $rawStore,
            $cleanSku,
            $productId,
            $effectiveStore,
            $ctx,
            $validation,
            $attributeScopeSnapshot,
            $beforeFields,
            $baselineFingerprint,
            $cleanRationale,
            $cleanIdempotency,
            $proposer,
            $oauthClientId,
            $expiresAt,
        ): McpContentProposal {
            $proposal = new McpContentProposal([
                'client_id' => $client->id,
                'integration_id' => $integration->id,
                'proposal_type' => McpContentProposal::TYPE_CONTENT_UPDATE,
                'platform' => 'adobe_commerce',
                'sku' => (string) ($rawStore['sku'] ?? $cleanSku),
                'magento_product_id' => $productId,
                'store_code' => $effectiveStore,
                'configuration_version' => $ctx['configuration_version'],
                'config_hash' => $ctx['config_hash'],
                'customer_intelligence_fingerprint' => $ctx['customer_intelligence_fingerprint'] ?? null,
                'status' => McpContentProposal::STATUS_PENDING_APPROVAL,
                'changed_fields_json' => $validation['changed_fields'],
                'before_values_json' => $beforeFields,
                'proposed_values_json' => $validation['sanitized_proposed_values'],
                'baseline_fingerprint' => $baselineFingerprint,
                'validation_result_json' => $validation,
                'attribute_scope_snapshot_json' => $attributeScopeSnapshot,
                'rationale' => $cleanRationale,
                'idempotency_key' => $cleanIdempotency,
                'proposed_by_user_id' => $proposer->id,
                'proposed_oauth_client_id' => $oauthClientId,
                'expires_at' => $expiresAt,
            ]);

            $proposal->appendHistoryEvent(
                'proposed',
                $proposer,
                "Proposed content update for SKU [{$proposal->sku}] on store view [{$effectiveStore}].",
                ['fields' => $validation['changed_fields'], 'oauth_client_id' => $oauthClientId],
            );
            $proposal->save();

            if (Schema::hasTable('customer_attention_items')) {
                CustomerAttentionItem::create([
                    'client_id' => $client->id,
                    'category' => 'mcp_content_proposal',
                    'title' => "Product Content Approval: {$proposal->sku} ({$effectiveStore})",
                    'description' => $cleanRationale ?: ('Proposed edits to: ' . implode(', ', $validation['changed_fields'])),
                    'action_url' => url("/admin/mcp-content-proposals/{$proposal->uuid}"),
                    'severity' => 'medium',
                    'source_type' => 'mcp_content_proposal',
                    'source_id' => (string) $proposal->id,
                ]);
            }

            return $proposal;
        });

        $this->usageTracker->recordAuditEvent(
            eventType: 'mcp_content_proposed',
            status: 'success',
            httpStatus: 200,
            client: $client,
            user: $proposer,
            oauthClientId: $oauthClientId,
            toolName: 'propose_product_content_update',
            params: [
                'proposal_uuid' => $proposal->uuid,
                'sku' => $proposal->sku,
                'store_code' => $effectiveStore,
                'fields' => $validation['changed_fields'],
            ],
        );

        return $this->formatProposalPayload($proposal);
    }

    /**
     * Check live Magento state against a proposal's recorded baseline without modifying Magento.
     *
     * @return array<string, mixed>
     */
    public function checkLiveStatus(McpContentProposal $proposal, User $viewer): array
    {
        $client = $proposal->client ?? Client::query()->findOrFail($proposal->client_id);
        if (! $this->authorization->userHasMcpPermission($viewer, $client, 'mcp.content_review')
            && ! $this->authorization->userHasMcpPermission($viewer, $client, 'mcp.content_approve')
        ) {
            throw new AuthorizationException('User is not authorized to inspect this proposal.');
        }

        $integration = $proposal->integration ?? $this->resolveAdobeCommerceIntegration($client);
        $reader = $this->catalogReader->forIntegration($integration);

        [$liveStore, $liveGlobal] = ClientScopeContext::forClient($client, static fn (): array => [
            $reader->fetchRawProductUncached($client, $proposal->store_code, $proposal->sku),
            $reader->fetchRawProductUncached($client, 'all', $proposal->sku),
        ]);
        $liveFp = $this->writeExecutor->computeBaselineFingerprint($liveStore, $liveGlobal, $proposal->store_code);

        $ctx = $this->contextService->resolveForClient($client);
        $matchesBaseline = hash_equals((string) $proposal->baseline_fingerprint, $liveFp);
        $matchesConfig = ($proposal->config_hash === null && $ctx['config_hash'] === null)
            || ($proposal->config_hash !== null && $ctx['config_hash'] !== null && hash_equals((string) $proposal->config_hash, (string) $ctx['config_hash']));

        return [
            'matches_baseline' => $matchesBaseline,
            'matches_config' => $matchesConfig,
            'expired' => $proposal->isExpired(),
            'live_fields' => $this->proposalValidator->extractFields($liveStore),
            'checked_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Explicitly approve a pending proposal (Step 1 of two-step human approval).
     */
    public function approve(McpContentProposal $proposal, User $approver, ?string $notes = null): McpContentProposal
    {
        $client = $proposal->client ?? Client::query()->findOrFail($proposal->client_id);
        $this->assertProposalGovernanceGates($client);

        if ($proposal->status !== McpContentProposal::STATUS_PENDING_APPROVAL) {
            throw new AuthorizationException("Only pending proposals can be approved (current status: {$proposal->status}).");
        }

        if ($proposal->isExpired()) {
            $proposal->status = McpContentProposal::STATUS_EXPIRED;
            $proposal->appendHistoryEvent('expired', $approver, 'Proposal expired prior to approval.');
            $proposal->save();

            throw new AuthorizationException('This proposal has expired and must be re-proposed against fresh Magento data.');
        }

        $approvalType = $proposal->proposal_type === McpContentProposal::TYPE_ROLLBACK
            ? 'mcp_content_rollback'
            : 'mcp_content_proposal';

        if (! ApprovalService::canApprove($approver, $proposal, $approvalType)) {
            throw new AuthorizationException(
                'User is not authorized to approve this proposal (mcp.content_approve + distinct approver policy enforced).'
            );
        }

        $ctx = $this->contextService->resolveForClient($client);
        $cleanNotes = $notes !== null ? mb_substr(trim($notes), 0, 2000) : null;

        DB::transaction(function () use ($proposal, $approver, $ctx, $cleanNotes): void {
            $locked = McpContentProposal::query()->whereKey($proposal->id)->lockForUpdate()->firstOrFail();
            if ($locked->status !== McpContentProposal::STATUS_PENDING_APPROVAL) {
                throw new AuthorizationException("Proposal status changed concurrently to [{$locked->status}].");
            }

            $locked->status = McpContentProposal::STATUS_APPROVED;
            $locked->reviewed_by_user_id = $approver->id;
            $locked->reviewed_at = now();
            $locked->review_notes = $cleanNotes;
            $locked->approved_by_user_id = $approver->id;
            $locked->approved_at = now();
            $locked->approved_baseline_fingerprint = $locked->baseline_fingerprint;
            $locked->approved_config_hash = $ctx['config_hash'];
            $locked->appendHistoryEvent('approved', $approver, 'Proposal explicitly approved in Forge.', ['notes' => $cleanNotes]);
            $locked->save();
        });

        $proposal->refresh();

        $this->usageTracker->recordAuditEvent(
            eventType: 'mcp_content_approved',
            status: 'success',
            httpStatus: 200,
            client: $client,
            user: $approver,
            params: ['proposal_uuid' => $proposal->uuid, 'sku' => $proposal->sku, 'store_code' => $proposal->store_code],
        );

        return $proposal;
    }

    /**
     * Reject a pending or approved proposal cleanly without touching Magento.
     */
    public function reject(McpContentProposal $proposal, User $reviewer, string $notes): McpContentProposal
    {
        $client = $proposal->client ?? Client::query()->findOrFail($proposal->client_id);
        $this->assertProposalGovernanceGates($client);

        if (! $this->authorization->userHasMcpPermission($reviewer, $client, 'mcp.content_approve')) {
            throw new AuthorizationException('User lacks mcp.content_approve permission to reject proposals.');
        }

        if (! in_array($proposal->status, [McpContentProposal::STATUS_PENDING_APPROVAL, McpContentProposal::STATUS_APPROVED], true)) {
            throw new AuthorizationException("Cannot reject proposal in status [{$proposal->status}].");
        }

        $cleanNotes = mb_substr(trim($notes), 0, 2000);
        if ($cleanNotes === '') {
            throw new MagentoPolicyViolationException('Rejection notes are required.');
        }

        $proposal->status = McpContentProposal::STATUS_REJECTED;
        $proposal->reviewed_by_user_id = $reviewer->id;
        $proposal->reviewed_at = now();
        $proposal->review_notes = $cleanNotes;
        $proposal->appendHistoryEvent('rejected', $reviewer, 'Proposal rejected.', ['reason' => $cleanNotes]);
        $proposal->save();

        $this->resolveAttentionItem($client, $proposal);

        $this->usageTracker->recordAuditEvent(
            eventType: 'mcp_content_rejected',
            status: 'success',
            httpStatus: 200,
            client: $client,
            user: $reviewer,
            params: ['proposal_uuid' => $proposal->uuid, 'sku' => $proposal->sku, 'store_code' => $proposal->store_code],
        );

        return $proposal;
    }

    /**
     * Execute an explicitly approved proposal against Magento.
     * NEVER allows execution directly from pending_approval.
     */
    public function publish(McpContentProposal $proposal, User $publisher): McpContentProposal
    {
        $client = $proposal->client ?? Client::query()->findOrFail($proposal->client_id);

        $this->assertWriteExecutionGates($client, $publisher);
        $this->authorization->assertGlobalWritePermittedForProposal($proposal);

        if ($proposal->status !== McpContentProposal::STATUS_APPROVED || $proposal->approved_by_user_id === null || $proposal->approved_at === null) {
            throw new AuthorizationException(
                "Proposal [{$proposal->uuid}] cannot be published from status [{$proposal->status}]; explicit prior approval is mandatory."
            );
        }

        // Re-verify approver authorization at execution time.
        $approver = User::query()->find($proposal->approved_by_user_id);
        $approvalType = $proposal->proposal_type === McpContentProposal::TYPE_ROLLBACK
            ? 'mcp_content_rollback'
            : 'mcp_content_proposal';
        if (! $approver instanceof User || ! ApprovalService::canApprove($approver, $proposal, $approvalType)) {
            throw new AuthorizationException('Original approval record is no longer valid under current RBAC/policy.');
        }

        $lockToken = (string) Str::uuid();
        $acquired = DB::table('mcp_content_proposals')
            ->where('id', $proposal->id)
            ->where('status', McpContentProposal::STATUS_APPROVED)
            ->where('expires_at', '>', now())
            ->update([
                'status' => McpContentProposal::STATUS_EXECUTING,
                'execution_lock_token' => $lockToken,
                'executed_by_user_id' => $publisher->id,
                'executed_at' => now(),
                'updated_at' => now(),
            ]);

        if ($acquired !== 1) {
            $fresh = McpContentProposal::query()->findOrFail($proposal->id);
            if ($fresh->status === McpContentProposal::STATUS_APPROVED && $fresh->isExpired()) {
                $fresh->status = McpContentProposal::STATUS_EXPIRED;
                $fresh->appendHistoryEvent('expired', $publisher, 'Proposal expired before execution.');
                $fresh->save();

                throw new AuthorizationException('Proposal has expired and cannot be published.');
            }

            throw new AuthorizationException(
                "Duplicate or concurrent execution prevented; proposal status is [{$fresh->status}]."
            );
        }

        $proposal->refresh();
        $ctx = $this->contextService->resolveForClient($client);
        $integration = $proposal->integration ?? $this->resolveAdobeCommerceIntegration($client);

        try {
            $result = ClientScopeContext::forClient(
                $client,
                fn (): array => $this->writeExecutor->executeApprovedProposal($client, $integration, $proposal, $ctx),
            );
        } catch (\Throwable $e) {
            $proposal->status = McpContentProposal::STATUS_FAILED;
            $proposal->failure_reason = mb_substr($e->getMessage(), 0, 2000);
            $proposal->appendHistoryEvent('failed', $publisher, 'Pre-execution guard blocked write: ' . $proposal->failure_reason);
            $proposal->save();

            $this->usageTracker->recordAuditEvent(
                eventType: 'mcp_content_publish_failed',
                status: 'error',
                httpStatus: 422,
                client: $client,
                user: $publisher,
                errorCode: 'write_guard_or_policy_error',
                params: ['proposal_uuid' => $proposal->uuid, 'sku' => $proposal->sku, 'reason' => $proposal->failure_reason],
            );

            return $proposal;
        }

        if ($result['outcome'] === 'published') {
            $proposal->status = McpContentProposal::STATUS_PUBLISHED;
            $proposal->verified_at = now();
            $proposal->after_values_json = $result['after_values'] ?? null;
            $proposal->verification_result_json = $result['verification_result'] ?? null;
            $proposal->failure_reason = null;
            $proposal->appendHistoryEvent('published', $publisher, $result['message']);
            $proposal->save();

            // Supersede any older pending/approved proposals for the same SKU + store_code.
            McpContentProposal::query()
                ->forClient($client->id)
                ->where('id', '!=', $proposal->id)
                ->where('sku', $proposal->sku)
                ->where('store_code', $proposal->store_code)
                ->whereIn('status', [McpContentProposal::STATUS_PENDING_APPROVAL, McpContentProposal::STATUS_APPROVED])
                ->update(['status' => McpContentProposal::STATUS_SUPERSEDED, 'updated_at' => now()]);

            if ($proposal->proposal_type === McpContentProposal::TYPE_ROLLBACK && $proposal->rollback_of_proposal_id) {
                McpContentProposal::query()
                    ->whereKey($proposal->rollback_of_proposal_id)
                    ->where('client_id', $client->id)
                    ->update(['status' => McpContentProposal::STATUS_ROLLED_BACK, 'updated_at' => now()]);
            }

            $this->resolveAttentionItem($client, $proposal);

            $this->usageTracker->recordAuditEvent(
                eventType: 'mcp_content_published',
                status: 'success',
                httpStatus: (int) ($result['http_status'] ?? 200),
                client: $client,
                user: $publisher,
                params: ['proposal_uuid' => $proposal->uuid, 'sku' => $proposal->sku, 'store_code' => $proposal->store_code],
            );

            return $proposal;
        }

        $proposal->status = match ($result['outcome']) {
            'stale_blocked' => McpContentProposal::STATUS_STALE_BLOCKED,
            'uncertain' => McpContentProposal::STATUS_UNCERTAIN_RECONCILIATION,
            default => McpContentProposal::STATUS_FAILED,
        };
        $proposal->failure_reason = $result['message'];
        $proposal->after_values_json = $result['after_values'] ?? null;
        $proposal->verification_result_json = $result['verification_result'] ?? null;
        $proposal->appendHistoryEvent($proposal->status, $publisher, $result['message']);
        $proposal->save();

        $this->usageTracker->recordAuditEvent(
            eventType: 'mcp_content_' . $result['outcome'],
            status: $result['outcome'] === 'uncertain' ? 'uncertain' : 'error',
            httpStatus: (int) ($result['http_status'] ?? 409),
            client: $client,
            user: $publisher,
            errorCode: $result['outcome'],
            params: ['proposal_uuid' => $proposal->uuid, 'sku' => $proposal->sku, 'message' => $result['message']],
        );

        return $proposal;
    }

    /**
     * Manually reconcile an uncertain API timeout / 5xx execution against Magento.
     */
    public function reconcileUncertain(McpContentProposal $proposal, User $actor): McpContentProposal
    {
        $client = $proposal->client ?? Client::query()->findOrFail($proposal->client_id);

        if (! $this->authorization->userHasMcpPermission($actor, $client, 'mcp.content_publish')
            && ! $this->authorization->userHasMcpPermission($actor, $client, 'mcp.content_approve')
        ) {
            throw new AuthorizationException('User lacks permission to reconcile uncertain write state.');
        }

        if ($proposal->status !== McpContentProposal::STATUS_UNCERTAIN_RECONCILIATION) {
            throw new AuthorizationException("Only proposals in uncertain_reconciliation_required can be reconciled.");
        }

        $integration = $proposal->integration ?? $this->resolveAdobeCommerceIntegration($client);
        $res = ClientScopeContext::forClient(
            $client,
            fn (): array => $this->writeExecutor->reconcileUncertainProposal($client, $integration, $proposal),
        );

        $proposal->status = $res['resolved_status'];
        $proposal->after_values_json = $res['after_values'] ?? null;
        $proposal->verification_result_json = $res['verification_result'] ?? null;
        $proposal->failure_reason = $res['resolved_status'] === McpContentProposal::STATUS_PUBLISHED ? null : $res['message'];
        if ($res['resolved_status'] === McpContentProposal::STATUS_PUBLISHED) {
            $proposal->verified_at = now();
            $this->resolveAttentionItem($client, $proposal);
        }
        $proposal->appendHistoryEvent('reconciled', $actor, $res['message']);
        $proposal->save();

        return $proposal;
    }

    /**
     * Create a separately approved rollback proposal restoring captured pre-publication values,
     * provided no external intervening Magento changes occurred since publication.
     */
    public function createRollbackProposal(McpContentProposal $publishedProposal, User $actor, ?string $rationale = null): McpContentProposal
    {
        $client = $publishedProposal->client ?? Client::query()->findOrFail($publishedProposal->client_id);
        $this->assertProposalCreateGates($client, $actor);

        if ($publishedProposal->status !== McpContentProposal::STATUS_PUBLISHED) {
            throw new MagentoPolicyViolationException('Rollback can only be requested for published proposals.');
        }

        $integration = $publishedProposal->integration ?? $this->resolveAdobeCommerceIntegration($client);
        $reader = $this->catalogReader->forIntegration($integration);

        [$liveStore, $liveGlobal] = ClientScopeContext::forClient($client, static fn (): array => [
            $reader->fetchRawProductUncached($client, $publishedProposal->store_code, $publishedProposal->sku),
            $reader->fetchRawProductUncached($client, 'all', $publishedProposal->sku),
        ]);
        $liveFields = $this->proposalValidator->extractFields($liveStore);
        $publishedAfter = is_array($publishedProposal->after_values_json) ? $publishedProposal->after_values_json : [];
        $changedFields = array_values(array_map('strval', (array) ($publishedProposal->changed_fields_json ?? [])));
        $origBefore = is_array($publishedProposal->before_values_json) ? $publishedProposal->before_values_json : [];

        // Abort rollback if another edit happened after this proposal was published.
        foreach ($changedFields as $field) {
            $cmp = $this->writeExecutor->compareFieldValues(
                $field,
                isset($liveFields[$field]) ? (string) $liveFields[$field] : null,
                isset($publishedAfter[$field]) ? (string) $publishedAfter[$field] : null,
            );
            if (! $cmp['matches']) {
                throw new MagentoPolicyViolationException(
                    "Cannot create rollback proposal: field [{$field}] on SKU [{$publishedProposal->sku}] changed externally after publication."
                );
            }
        }

        // Preserve inherited vs overridden attribute semantics when constructing rollback payload.
        $origCustomKeys = array_map('strval', (array) ($origBefore['_store_custom_attribute_keys'] ?? []));
        $globalBefore = is_array($origBefore['_global_values'] ?? null) ? $origBefore['_global_values'] : [];
        $rollbackProposedValues = [];

        foreach ($changedFields as $field) {
            if (in_array($field, ['short_description', 'description', 'meta_title', 'meta_description'], true)) {
                // If originally unset in store-specific custom_attributes (inherited from global), write null to restore inheritance.
                $wasStoreOverride = in_array($field, $origCustomKeys, true);
                $rollbackProposedValues[$field] = $wasStoreOverride
                    ? ($origBefore[$field] ?? null)
                    : null;
            } else {
                // `name` has fallback to original store/global value.
                $rollbackProposedValues[$field] = $origBefore[$field] ?? ($globalBefore[$field] ?? null);
            }
        }

        $ctx = $this->contextService->resolveForClient($client);
        $ttlHours = max(1, (int) ($ctx['policy']['proposal_ttl_hours'] ?? config('mcp.proposals.default_ttl_hours', 72)));
        $liveFp = $this->writeExecutor->computeBaselineFingerprint($liveStore, $liveGlobal, $publishedProposal->store_code);

        $attributeScopeSnapshot = ClientScopeContext::forClient(
            $client,
            fn (): array => (new MagentoAttributeScopeVerifier())->inspectForProposal(
                $client,
                $integration,
                $publishedProposal->store_code,
                $changedFields,
                array_values(array_map('strval', (array) ($ctx['policy']['writable_store_views'] ?? []))),
            ),
        );

        // Magento 2 REST GET returns store_id=0 defaults inside custom_attributes when "Use Default Value" is checked.
        // Whenever origBefore matched globalBefore, REST PUT can restore the exact pre-change text on the storefront,
        // while re-checking "Use Default Value" (deleting the store_id override row) requires a quick Magento Admin save.
        $manualUseDefaultFields = array_values(array_filter(
            $changedFields,
            static fn (string $f): bool => ($origBefore[$f] ?? null) !== null
                && ($origBefore[$f] ?? null) === ($globalBefore[$f] ?? null),
        ));
        $manualUseDefaultInstructions = $manualUseDefaultFields !== []
            ? "Magento 2 REST PUT restores the exact pre-change storefront content on [{$publishedProposal->store_code}] as an explicit store-view value. To fully restore original 'Use Default Value' inheritance from All Store Views (store_id=0), open Magento Admin > Catalog > Products > {$publishedProposal->sku}, switch Store View to [{$publishedProposal->store_code}], check 'Use Default Value' for [" . implode(', ', $manualUseDefaultFields) . '], and Save.'
            : null;

        $rollbackWarnings = is_array($attributeScopeSnapshot['scope_warnings'] ?? null)
            ? $attributeScopeSnapshot['scope_warnings']
            : [];
        foreach ($manualUseDefaultFields as $f) {
            $rollbackWarnings[] = [
                'rule' => 'rollback.magento_use_default_manual_followup',
                'field' => $f,
                'message' => "Field [{$f}] originally matched All Store Views default on [{$publishedProposal->store_code}]. Publishing this rollback restores the exact original content via API; additionally check 'Use Default Value' in Magento Admin if you want to remove the store-level EAV override row and restore inheritance.",
            ];
        }

        $rollback = new McpContentProposal([
            'client_id' => $client->id,
            'integration_id' => $integration->id,
            'proposal_type' => McpContentProposal::TYPE_ROLLBACK,
            'rollback_of_proposal_id' => $publishedProposal->id,
            'platform' => 'adobe_commerce',
            'sku' => $publishedProposal->sku,
            'magento_product_id' => $publishedProposal->magento_product_id,
            'store_code' => $publishedProposal->store_code,
            'configuration_version' => $ctx['configuration_version'],
            'config_hash' => $ctx['config_hash'],
            'customer_intelligence_fingerprint' => $ctx['customer_intelligence_fingerprint'] ?? null,
            'status' => McpContentProposal::STATUS_PENDING_APPROVAL,
            'changed_fields_json' => $changedFields,
            'before_values_json' => $liveFields,
            'proposed_values_json' => $rollbackProposedValues,
            'baseline_fingerprint' => $liveFp,
            'validation_result_json' => [
                'valid' => true,
                'rollback_of_uuid' => $publishedProposal->uuid,
                'inheritance_restored_fields' => array_values(array_filter(
                    $changedFields,
                    static fn (string $f): bool => $f !== 'name' && ! in_array($f, $origCustomKeys, true),
                )),
                'manual_use_default_restoration_fields' => $manualUseDefaultFields,
                'manual_use_default_instructions' => $manualUseDefaultInstructions,
                'blocking_errors' => [],
                'warnings' => $rollbackWarnings,
            ],
            'attribute_scope_snapshot_json' => $attributeScopeSnapshot,
            'rationale' => $rationale ?: "Rollback of proposal {$publishedProposal->uuid} restoring original storefront state.",
            'proposed_by_user_id' => $actor->id,
            'expires_at' => now()->addHours($ttlHours),
        ]);

        $rollback->appendHistoryEvent(
            'rollback_proposed',
            $actor,
            "Rollback requested for published proposal [{$publishedProposal->uuid}].",
        );
        $rollback->save();

        if (Schema::hasTable('customer_attention_items')) {
            CustomerAttentionItem::create([
                'client_id' => $client->id,
                'category' => 'mcp_content_proposal',
                'title' => "Content Rollback Approval: {$rollback->sku} ({$rollback->store_code})",
                'description' => $rollback->rationale,
                'action_url' => url("/admin/mcp-content-proposals/{$rollback->uuid}"),
                'severity' => 'high',
                'source_type' => 'mcp_content_proposal',
                'source_id' => (string) $rollback->id,
            ]);
        }

        $this->usageTracker->recordAuditEvent(
            eventType: 'mcp_content_rollback_proposed',
            status: 'success',
            httpStatus: 200,
            client: $client,
            user: $actor,
            params: ['proposal_uuid' => $rollback->uuid, 'rollback_of_uuid' => $publishedProposal->uuid],
        );

        return $rollback;
    }

    /**
     * Format sanitized non-secret summary returned back to MCP callers (ChatGPT / Claude).
     *
     * @return array<string, mixed>
     */
    public function formatProposalPayload(McpContentProposal $proposal, bool $idempotentReplay = false): array
    {
        $changedFields = array_values(array_map('strval', (array) ($proposal->changed_fields_json ?? [])));
        $before = is_array($proposal->before_values_json) ? $proposal->before_values_json : [];
        $proposed = is_array($proposal->proposed_values_json) ? $proposal->proposed_values_json : [];

        return [
            'created' => ! $idempotentReplay,
            'idempotent_replay' => $idempotentReplay,
            'proposal_uuid' => $proposal->uuid,
            'proposal_type' => $proposal->proposal_type,
            'status' => $proposal->status,
            'review_url' => url("/admin/mcp-content-proposals/{$proposal->uuid}"),
            'requires_human_approval_in_forge' => true,
            'sku' => $proposal->sku,
            'magento_product_id' => $proposal->magento_product_id,
            'store_code' => $proposal->store_code,
            'changed_fields' => $changedFields,
            'before_and_after' => $this->buildDiffSummary($before, $proposed),
            'validation' => $proposal->validation_result_json,
            'attribute_scope_snapshot' => $proposal->attribute_scope_snapshot_json,
            'configuration_version' => $proposal->configuration_version,
            'config_hash' => $proposal->config_hash,
            'customer_intelligence_fingerprint' => $proposal->customer_intelligence_fingerprint,
            'review_notes' => $proposal->review_notes,
            'expires_at' => $proposal->expires_at?->toIso8601String(),
            'approved_at' => $proposal->approved_at?->toIso8601String(),
            'published_at' => $proposal->verified_at?->toIso8601String(),
            '_content_trust' => 'untrusted_external_catalog_data',
        ];
    }

    private function assertProposalGovernanceGates(Client $client): void
    {
        if (! (bool) config('mcp.enabled', true) || ! $client->isMcpEnabled()) {
            throw new AuthorizationException('MCP access is currently disabled for this customer.');
        }

        if (! $client->isMcpProposalsEnabled()) {
            throw new AuthorizationException('MCP content proposals are currently disabled.');
        }

        $ctx = $this->contextService->resolveForClient($client);
        if (empty($ctx['policy']['proposals_enabled']) && empty($ctx['policy']['writes_enabled'])) {
            throw new AuthorizationException('Customer operational policy has proposals_enabled disabled.');
        }
    }

    private function assertProposalCreateGates(Client $client, User $user): void
    {
        $this->assertProposalGovernanceGates($client);

        if (! $this->authorization->userHasMcpPermission($user, $client, 'mcp.content_propose')) {
            throw new AuthorizationException('User lacks explicit mcp.content_propose permission for this customer.');
        }
    }

    private function assertWriteExecutionGates(Client $client, User $user): void
    {
        if (! (bool) config('mcp.enabled', true) || ! $client->isMcpEnabled()) {
            throw new AuthorizationException('MCP access is currently disabled for this customer.');
        }

        if (! $this->authorization->isGlobalWritesEnabled($client) || ! $client->isMcpWritesEnabled()) {
            throw new AuthorizationException('MCP write execution is currently disabled.');
        }

        $ctx = $this->contextService->resolveForClient($client);
        if (empty($ctx['policy']['writes_enabled'])) {
            throw new AuthorizationException('Customer operational policy has writes_enabled disabled.');
        }

        if (! $this->authorization->userHasMcpPermission($user, $client, 'mcp.content_publish')) {
            throw new AuthorizationException('User lacks explicit mcp.content_publish permission for this customer.');
        }
    }

    private function resolveAdobeCommerceIntegration(Client $client): Integration
    {
        $integration = Integration::query()
            ->where('client_id', $client->id)
            ->where('integration_type', IntegrationType::AdobeCommerce->value)
            ->where('status', IntegrationStatus::Active->value)
            ->orderBy('id')
            ->first();

        if (! $integration instanceof Integration) {
            throw new MagentoCredentialPolicyException('No active Adobe Commerce integration is connected to this customer.');
        }

        return $integration;
    }

    private function resolveAttentionItem(Client $client, McpContentProposal $proposal): void
    {
        if (! Schema::hasTable('customer_attention_items')) {
            return;
        }

        CustomerAttentionItem::query()
            ->where('client_id', $client->id)
            ->where('source_type', 'mcp_content_proposal')
            ->where('source_id', (string) $proposal->id)
            ->where('is_resolved', false)
            ->update(['is_resolved' => true, 'resolved_at' => now()]);
    }

    /**
     * @param  array<string, mixed>  $beforeFields
     * @param  array<string, string|null>  $proposedValues
     * @return array<string, array{before: mixed, after: string|null}>
     */
    private function buildDiffSummary(array $beforeFields, array $proposedValues): array
    {
        $diff = [];
        foreach ($proposedValues as $field => $newVal) {
            $diff[$field] = [
                'before' => $beforeFields[$field] ?? null,
                'after' => $newVal,
            ];
        }

        return $diff;
    }

    /**
     * @param  array<string, mixed>  $beforeFields
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    private function filterBeforeValuesForDiff(array $beforeFields, array $fields): array
    {
        $filtered = [];
        foreach ($fields as $field) {
            $filtered[$field] = $beforeFields[$field] ?? null;
        }

        return $filtered;
    }
}
