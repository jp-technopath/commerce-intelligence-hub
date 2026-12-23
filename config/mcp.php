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

    // Fail-closed safety lock: keep real external or integrated customers blocked until approved per pilot.
    'allow_external_customers' => (bool) env('MCP_ALLOW_EXTERNAL_CUSTOMERS', env('APP_ENV') === 'testing'),

    // Granular per-customer pilot allowlist when global allow_external_customers is false.
    'approved_pilot_client_slugs' => $parseCsv(env('MCP_APPROVED_PILOT_SLUGS'), []),

    // Internal operator email domains enforced when a customer's policy sets internal_staff_only = true.
    'internal_staff_domains' => $parseCsv(env('MCP_INTERNAL_STAFF_DOMAINS'), ['technopath.co']),

    // Hard server-side read-only floor during Phase 2; Phase 3 controlled writes stay disabled by default.
    'read_only_mode' => ! (bool) env('MCP_WRITES_ENABLED', false),

    // Phase 3 global proposal switch: allows drafting/reviewing/approving proposals while Magento writes remain disabled.
    'proposals_enabled' => (bool) env('MCP_PROPOSALS_ENABLED', true),

    // Phase 3 global write kill switch (MUST remain false unless explicitly authorized).
    'writes_enabled' => (bool) env('MCP_WRITES_ENABLED', false),

    'proposals' => [
        'default_ttl_hours' => (int) env('MCP_PROPOSAL_DEFAULT_TTL_HOURS', 72),
        'max_ttl_hours' => 168,
        'max_field_bytes' => 65_535,
    ],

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
        'protocol_per_minute' => (int) env('MCP_PROTOCOL_RATE_LIMIT_PER_MINUTE', 120),
        'dcr_per_minute' => (int) env('MCP_DCR_RATE_LIMIT_PER_MINUTE', 10),
    ],

    'tool_search' => [
        'max_tool_calls' => 10,
        'max_output_bytes' => 65_536,
    ],

    'catalog_limits' => [
        'max_page_size' => 25,
        'default_page_size' => 20,
        'max_bulk_product_skus' => (int) env('MCP_MAX_BULK_PRODUCT_SKUS', 20),
        'max_configurable_children' => 100,
        'max_inventory_skus' => 10,
        'max_category_depth' => 8,
        'max_category_nodes' => 200,
        'metadata_cache_ttl_seconds' => 900,
        'entity_cache_ttl_seconds' => (int) env('MCP_ENTITY_CACHE_TTL_SECONDS', 180),
    ],

    'magento' => [
        'allow_shared_integration_token' => (bool) env('MCP_MAGENTO_ALLOW_SHARED_TOKEN', false),
        'allow_admin_user_credentials' => (bool) env('MCP_MAGENTO_ALLOW_ADMIN_CREDENTIALS', false),
        'timeout_seconds' => (int) env('MCP_MAGENTO_TIMEOUT_SECONDS', 25),
    ],

    'clients' => [],

];
