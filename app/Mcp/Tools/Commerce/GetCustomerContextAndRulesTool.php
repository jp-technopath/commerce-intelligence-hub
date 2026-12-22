<?php

namespace App\Mcp\Tools\Commerce;

use App\Models\Client;
use App\Services\Mcp\McpCustomerContextService;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('get_customer_context_and_rules')]
#[Title('Customer Business Context, Rules & Policy')]
#[Description('Retrieve the authorized customer business knowledge, versioned catalog rules, allowed store views, operational limits, and active platform posture.')]
#[IsReadOnly]
#[IsIdempotent]
class GetCustomerContextAndRulesTool extends AbstractCommerceReadTool
{
    protected bool $requiresCommerceIntegration = false;

    /**
     * @return array<string, mixed>
     */
    public function schema(JsonSchema $schema): array
    {
        return [];
    }

    public function handle(Request $request, McpCustomerContextService $contextService): Response|ResponseFactory
    {
        return $this->runReadTool(function (Client $client) use ($contextService): array {
            $ctx = $contextService->resolveForClient($client);
            $proposalWorkflowActive = $client->isMcpProposalsEnabled()
                && ((bool) ($ctx['policy']['proposals_enabled'] ?? false) || (bool) ($ctx['policy']['writes_enabled'] ?? false));
            $writeExecutionActive = app(\App\Services\Mcp\McpAuthorizationService::class)->isGlobalWritesEnabled($client)
                && $client->isMcpWritesEnabled()
                && (bool) ($ctx['policy']['writes_enabled'] ?? false);

            return [
                'client' => [
                    'id' => $client->id,
                    'slug' => $client->slug,
                    'name' => $client->name,
                    'platform_type' => $client->platform_type,
                    'timezone' => $client->timezone,
                    'currency' => $client->currency,
                ],
                'configuration_version' => $ctx['configuration_version'],
                'config_hash' => $ctx['config_hash'],
                'activated_at' => $ctx['activated_at'],
                'customer_intelligence_fingerprint' => $ctx['customer_intelligence_fingerprint'],
                'knowledge' => $ctx['knowledge'],
                'rules' => $ctx['rules'],
                'policy' => $ctx['policy'],
                'integration_posture' => $ctx['integration_posture'],
                'shared_intelligence_layers' => $ctx['shared_intelligence_layers'],
                'safety_posture' => [
                    'read_only_mode' => ! $writeExecutionActive,
                    'write_operations_enabled' => $writeExecutionActive,
                    'direct_ai_writes_permitted' => false,
                    'proposal_workflow_enabled' => $proposalWorkflowActive,
                    'order_and_pii_endpoints_blocked' => true,
                ],
            ];
        });
    }
}
