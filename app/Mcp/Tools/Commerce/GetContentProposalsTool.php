<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Commerce;

use App\Models\Client;
use App\Models\McpContentProposal;
use App\Services\Mcp\Commerce\McpContentProposalService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_content_proposals')]
#[Title('Get Product Content Proposals')]
#[Description('List or inspect Phase 3 product content proposals, reviewer decisions, validation warnings, and verification status for the authorized customer workspace.')]
#[IsReadOnly]
#[IsIdempotent]
class GetContentProposalsTool extends AbstractCommerceProposalTool
{
    protected array $requiredPermissions = ['mcp.content_propose', 'mcp.content_approve', 'mcp.content_publish'];

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'proposal_uuid' => $schema->string()->description('Optional specific proposal UUID to inspect.'),
            'sku' => $schema->string()->description('Optional SKU filter.'),
            'status' => $schema->string()->description('Optional status filter (pending_approval, approved, rejected, published, stale_blocked, failed, uncertain_reconciliation_required, rolled_back).'),
            'page_size' => $schema->integer()->description('Maximum proposals to return (1-25).')->min(1)->max(25),
        ];
    }

    public function handle(Request $request, McpContentProposalService $proposalService): Response|ResponseFactory
    {
        $validated = $request->validate([
            'proposal_uuid' => ['nullable', 'uuid'],
            'sku' => ['nullable', 'string', 'max:128'],
            'status' => ['nullable', 'string', 'max:40'],
            'page_size' => ['nullable', 'integer', 'min:1', 'max:25'],
        ]);

        return $this->runProposalTool(function (Client $client) use ($proposalService, $validated): array {
            $limit = max(1, min((int) ($validated['page_size'] ?? 10), 25));

            $query = McpContentProposal::query()
                ->forClient($client->id)
                ->when(! empty($validated['proposal_uuid']), fn ($q) => $q->where('uuid', $validated['proposal_uuid']))
                ->when(! empty($validated['sku']), fn ($q) => $q->where('sku', trim((string) $validated['sku'])))
                ->when(! empty($validated['status']), fn ($q) => $q->where('status', trim((string) $validated['status'])))
                ->orderByDesc('id');

            $proposals = $query->limit($limit)->get();

            return [
                'client_slug' => $client->slug,
                'count' => $proposals->count(),
                'proposals' => $proposals->map(fn (McpContentProposal $p): array => $proposalService->formatProposalPayload($p))->values()->all(),
                '_content_trust' => 'untrusted_external_catalog_data',
            ];
        });
    }
}
