<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Commerce;

use App\Models\Client;
use App\Models\User;
use App\Services\Mcp\Commerce\McpContentProposalService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('propose_product_content_update')]
#[Title('Propose Product Content Update')]
#[Description('Create (or dry-run preview) a validated product content change proposal for an existing Magento product across name, short_description, description, meta_title, or meta_description. Never executes Magento writes directly; returns a Forge review link for explicit human approval.')]
class ProposeProductContentUpdateTool extends AbstractCommerceProposalTool
{
    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [
            'sku' => $schema->string()
                ->description('Exact SKU of an existing Magento product.')
                ->required(),
            'store_code' => $schema->string()
                ->description('Explicit authorized storefront view code (e.g. default or en_us). Global/admin scopes are prohibited.'),
            'proposed_fields' => $schema->object([
                'name' => $schema->string()->description('Proposed product name (plain text only).'),
                'short_description' => $schema->string()->description('Proposed short description (clean HTML allowed per customer rules).'),
                'description' => $schema->string()->description('Proposed long description (clean HTML allowed per customer rules; PageBuilder content is protected).'),
                'meta_title' => $schema->string()->description('Proposed SEO meta title (plain text only).'),
                'meta_description' => $schema->string()->description('Proposed SEO meta description (plain text only).'),
            ])
                ->withoutAdditionalProperties()
                ->description('Permitted content fields to update. All pricing, inventory, SKU, category, URL, and image fields are protected.')
                ->required(),
            'rationale' => $schema->string()
                ->description('Clear explanation of the proposed content improvements for the human reviewer.'),
            'dry_run' => $schema->boolean()
                ->description('When true, validates against customer rules and returns the before/after diff without saving a proposal.'),
            'idempotency_key' => $schema->string()
                ->description('Optional idempotency key to prevent duplicate proposal creation on client retry.'),
        ];
    }

    public function handle(Request $request, McpContentProposalService $proposalService): Response|ResponseFactory
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:128'],
            'store_code' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_]+$/'],
            'proposed_fields' => ['required', 'array', 'min:1'],
            'rationale' => ['nullable', 'string', 'max:2000'],
            'dry_run' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        return $this->runProposalTool(function (Client $client, User $user, ?string $oauthClientId) use ($proposalService, $validated): array {
            return $proposalService->propose(
                client: $client,
                proposer: $user,
                sku: (string) $validated['sku'],
                storeCode: $validated['store_code'] ?? null,
                proposedFields: (array) $validated['proposed_fields'],
                rationale: $validated['rationale'] ?? null,
                dryRun: (bool) ($validated['dry_run'] ?? false),
                idempotencyKey: $validated['idempotency_key'] ?? null,
                oauthClientId: $oauthClientId,
            );
        });
    }
}
