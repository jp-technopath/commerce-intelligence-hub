<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\ConnectionDiagnosticsTool;
use App\Mcp\Tools\PingTool;
use App\Mcp\Tools\WhoAmITool;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

#[Name('Forge MCP Diagnostic Gateway')]
#[Version('0.1.0-poc')]
#[Instructions('Phase 1 staging and diagnostic MCP server. Strictly read-only diagnostic tools bound to a single authorized Forge customer workspace; zero production customer data or write operations are exposed.')]
class ForgeDiagnosticServer extends Server
{
    /**
     * @var array<int, class-string<\Laravel\Mcp\Server\Tool>>
     */
    protected array $tools = [
        PingTool::class,
        WhoAmITool::class,
        ConnectionDiagnosticsTool::class,
    ];
}
