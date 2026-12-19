<?php

$parseCsv = static function (?string $raw, array $default): array {
    if ($raw === null || trim($raw) === '') {
        return $default;
    }

    $items = array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $v): bool => $v !== ''));

    // Security invariant: never permit wildcard redirect/origin values via env injection.
    $filtered = array_values(array_filter($items, static fn (string $v): bool => $v !== '*'));

    return $filtered !== [] ? $filtered : $default;
};

return [

    'enabled' => (bool) env('MCP_ENABLED', true),

    'environment_mode' => env('MCP_ENVIRONMENT_MODE', 'controlled_diagnostic_validation'),

    // Fail-closed safety lock: keep real external or integrated customers blocked until Phase 1 validation completes.
    'allow_external_customers' => (bool) env('MCP_ALLOW_EXTERNAL_CUSTOMERS', env('APP_ENV') === 'testing'),

    // Persist dynamically registered clients in oauth_clients for auditability and revocation.
    'stateless_clients' => false,

    'redirect_domains' => $parseCsv(env('MCP_ALLOWED_REDIRECT_DOMAINS'), [
        'https://chatgpt.com',
        'https://chat.openai.com',
        'https://platform.openai.com',
        'https://claude.ai',
        'https://claude.com',
        'http://localhost',
        'http://127.0.0.1',
    ]),

    'custom_schemes' => $parseCsv(env('MCP_ALLOWED_CUSTOM_SCHEMES'), [
        'claude',
    ]),

    'allowed_origins' => $parseCsv(env('MCP_ALLOWED_ORIGINS'), [
        'https://chatgpt.com',
        'https://chat.openai.com',
        'https://claude.ai',
        'https://claude.com',
    ]),

    'authorization_server' => env('MCP_AUTHORIZATION_SERVER'),

    'access_token_ttl_minutes' => (int) env('MCP_ACCESS_TOKEN_TTL_MINUTES', 60),

    'refresh_token_ttl_days' => (int) env('MCP_REFRESH_TOKEN_TTL_DAYS', 14),

    'rate_limits' => [
        'requests_per_minute' => (int) env('MCP_RATE_LIMIT_PER_MINUTE', 60),
        'dcr_per_minute' => (int) env('MCP_DCR_RATE_LIMIT_PER_MINUTE', 10),
    ],

    'tool_search' => [
        'max_tool_calls' => 10,
        'max_output_bytes' => 65_536,
    ],

    'clients' => [],

];
