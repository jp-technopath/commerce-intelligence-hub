<?php

declare(strict_types=1);

namespace App\Filament\Resources\McpContentProposalResource\Pages;

use App\Filament\Resources\McpContentProposalResource;
use Filament\Resources\Pages\ListRecords;

class ListMcpContentProposals extends ListRecords
{
    protected static string $resource = McpContentProposalResource::class;
}
