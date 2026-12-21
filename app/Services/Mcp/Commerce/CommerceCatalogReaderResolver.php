<?php

namespace App\Services\Mcp\Commerce;

use App\Enums\IntegrationStatus;
use App\Enums\IntegrationType;
use App\Models\Client;
use App\Models\Integration;
use App\Services\Connectors\Magento\Exceptions\MagentoCredentialPolicyException;
use App\Services\Mcp\Commerce\Contracts\CommerceCatalogReaderInterface;
use App\Services\Mcp\Commerce\Magento\MagentoCatalogReadService;

class CommerceCatalogReaderResolver
{
    public function resolveIntegrationForClient(Client $client): ?Integration
    {
        return Integration::query()
            ->where('client_id', $client->id)
            ->where('integration_type', IntegrationType::AdobeCommerce->value)
            ->where('status', IntegrationStatus::Active->value)
            ->orderBy('id')
            ->first();
    }

    public function supports(Client $client): bool
    {
        return $this->resolveIntegrationForClient($client) !== null;
    }

    public function resolveForClient(Client $client): CommerceCatalogReaderInterface
    {
        $integration = $this->resolveIntegrationForClient($client);
        if (! $integration instanceof Integration) {
            throw new MagentoCredentialPolicyException(
                'No active commerce platform integration is available for this customer workspace.'
            );
        }

        return app(MagentoCatalogReadService::class)->forIntegration($integration);
    }
}
