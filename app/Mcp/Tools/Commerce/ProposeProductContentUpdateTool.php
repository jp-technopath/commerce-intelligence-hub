<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Commerce;

use App\Models\Client;
use App\Models\User;
use App\Services\Mcp\Commerce\McpContentProposalService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;

#[Name('propose_product_content_update')]
#[Title('Propose Product Content Update')]
#[Description('Create (or dry_run preview) a validated product content change proposal across name, short_description, description, meta_title, or meta_description. Prefer text_replacements for targeted spelling/text edits inside HTML, inline styles, PageBuilder, or customer dynamic variation blocks (preserving surrounding HTML/CSS byte-for-byte). Update modes text_replacements and proposed_fields are strictly mutually exclusive. Mandatory workflow: preview with dry_run=true first, explain diffs and warnings to the user, obtain explicit confirmation, then create the proposal and return review_url. Never auto-submit on general audit requests.')]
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
                ->description('Explicit authorized storefront view code (e.g. transparts or en_us). Global/admin scopes are prohibited.'),
            'text_replacements' => $schema->array()
                ->description('Targeted plain-text replacements preserving all surrounding HTML, styles, entities, PageBuilder, and dynamic blocks. Mutually exclusive with proposed_fields.')
                ->items($schema->object([
                    'field' => $schema->string()
                        ->description('Target field: name, short_description, description, meta_title, or meta_description.')
                        ->required(),
                    'find' => $schema->string()
                        ->description('Exact visible plain-text substring to replace (must be unambiguous when occurrence="single").')
                        ->required(),
                    'replace' => $schema->string()
                        ->description('Replacement plain-text substring (no HTML tags, scripts, CSS, directives, or altered technical identifiers).')
                        ->required(),
                    'occurrence' => $schema->string()
                        ->description('Optional: "single" (default, rejects if >1 match) or "all" (requires dry_run preview + confirm_multiple_occurrences=true).'),
                ])),
            'confirm_multiple_occurrences' => $schema->boolean()
                ->description('Required true when persisting (dry_run=false) a text_replacements entry with occurrence="all" that matches multiple occurrences after preview.'),
            'proposed_fields' => $schema->object([
                'name' => $schema->string()->description('Proposed product name (plain text only).'),
                'short_description' => $schema->string()->description('Proposed full short description (clean HTML per customer rules; fails if field has PageBuilder/dynamic content).'),
                'description' => $schema->string()->description('Proposed full long description (clean HTML per customer rules; PageBuilder & dynamic content are protected).'),
                'meta_title' => $schema->string()->description('Proposed SEO meta title (plain text only).'),
                'meta_description' => $schema->string()->description('Proposed SEO meta description (plain text only).'),
            ])
                ->withoutAdditionalProperties()
                ->description('Full-field replacement payload. Mutually exclusive with text_replacements. Use text_replacements when editing copy inside existing HTML/PageBuilder/dynamic blocks.'),
            'rationale' => $schema->string()
                ->description('Clear explanation of the proposed content improvements for the human reviewer.'),
            'dry_run' => $schema->boolean()
                ->description('When true, validates against customer rules and returns before/after diffs without saving a proposal.'),
            'idempotency_key' => $schema->string()
                ->description('Optional idempotency key to prevent duplicate proposal creation on client retry.'),
        ];
    }

    public function handle(Request $request, McpContentProposalService $proposalService): Response|ResponseFactory
    {
        $validated = $request->validate([
            'sku' => ['required', 'string', 'max:128'],
            'store_code' => ['nullable', 'string', 'max:64', 'regex:/^[a-zA-Z0-9_]+$/'],
            'text_replacements' => ['nullable', 'array', 'max:25'],
            'text_replacements.*.field' => ['required', 'string', 'max:64'],
            'text_replacements.*.find' => ['required', 'string', 'min:1', 'max:2000'],
            'text_replacements.*.replace' => ['present', 'string', 'max:2000'],
            'text_replacements.*.occurrence' => ['nullable', 'string', 'in:single,all'],
            'confirm_multiple_occurrences' => ['nullable', 'boolean'],
            'proposed_fields' => ['nullable', 'array'],
            'rationale' => ['nullable', 'string', 'max:2000'],
            'dry_run' => ['nullable', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $hasReplacements = ! empty($validated['text_replacements']);
        $hasProposedFields = ! empty($validated['proposed_fields']);

        if ($hasReplacements && $hasProposedFields) {
            throw ValidationException::withMessages([
                'text_replacements' => ['Update modes are mutually exclusive: supply either text_replacements OR proposed_fields, never both.'],
            ]);
        }

        if (! $hasReplacements && ! $hasProposedFields) {
            throw ValidationException::withMessages([
                'text_replacements' => ['Supply either text_replacements (recommended for targeted fixes inside HTML/PageBuilder) or proposed_fields.'],
            ]);
        }

        return $this->runProposalTool(function (Client $client, User $user, ?string $oauthClientId) use ($proposalService, $validated, $hasReplacements): array {
            return $proposalService->propose(
                client: $client,
                proposer: $user,
                sku: (string) $validated['sku'],
                storeCode: $validated['store_code'] ?? null,
                proposedFields: $hasReplacements ? [] : (array) ($validated['proposed_fields'] ?? []),
                rationale: $validated['rationale'] ?? null,
                dryRun: (bool) ($validated['dry_run'] ?? false),
                idempotencyKey: $validated['idempotency_key'] ?? null,
                oauthClientId: $oauthClientId,
                textReplacements: $hasReplacements ? (array) ($validated['text_replacements'] ?? []) : [],
                confirmMultipleOccurrences: (bool) ($validated['confirm_multiple_occurrences'] ?? false),
            );
        });
    }
}
