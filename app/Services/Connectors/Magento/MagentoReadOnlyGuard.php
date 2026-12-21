<?php

namespace App\Services\Connectors\Magento;

use App\Services\Connectors\Magento\Exceptions\MagentoPolicyViolationException;

/**
 * Server-side fail-closed guard restricting MCP Adobe Commerce requests strictly
 * to HTTP GET operations and an explicit allowlist of read-only catalog,
 * attribute, category, stock, and store-view endpoints.
 */
class MagentoReadOnlyGuard
{
    /**
     * Strict path patterns permitted after optional /rest/{storeCode} prefix.
     *
     * @var array<int, string>
     */
    private const ALLOWED_V1_PATH_REGEXES = [
        '#^/V1/store/websites$#',
        '#^/V1/store/storeGroups$#',
        '#^/V1/store/storeViews$#',
        '#^/V1/store/storeConfigs$#',
        '#^/V1/products$#',
        '#^/V1/products/attributes$#',
        '#^/V1/products/attributes/[a-zA-Z0-9_%.\-]+$#',
        '#^/V1/products/attribute-sets/sets/list$#',
        '#^/V1/products/attribute-sets/\d+/attributes$#',
        '#^/V1/products/(?!attributes(?:/|$)|attribute-sets(?:/|$)|types(?:/|$)|options(?:/|$)|media(?:/|$))[a-zA-Z0-9_%.\-+]+$#',
        '#^/V1/configurable-products/[a-zA-Z0-9_%.\-+]+/children$#',
        '#^/V1/configurable-products/[a-zA-Z0-9_%.\-+]+/options/all$#',
        '#^/V1/categories$#',
        '#^/V1/categories/list$#',
        '#^/V1/stockItems/[a-zA-Z0-9_%.\-+]+$#',
        '#^/V1/inventory/source-items$#',
    ];

    /**
     * Validate and build a safe outbound URL for read-only Magento catalog calls.
     *
     * @param  array<string, mixed>  $queryParams
     */
    public function assertAllowedRequest(
        string $httpMethod,
        string $baseUrl,
        string $relativePath,
        array $queryParams = [],
    ): string {
        if (strtoupper(trim($httpMethod)) !== 'GET') {
            throw new MagentoPolicyViolationException(
                "Blocked non-read HTTP method [{$httpMethod}]. Phase 2 MCP permits GET requests only."
            );
        }

        $normalizedBase = rtrim(trim($baseUrl), '/');
        $parsedBase = parse_url($normalizedBase);
        if (! is_array($parsedBase) || empty($parsedBase['scheme']) || empty($parsedBase['host'])) {
            throw new MagentoPolicyViolationException('Invalid Magento base_url configuration.');
        }

        $scheme = strtolower((string) $parsedBase['scheme']);
        $host = strtolower((string) $parsedBase['host']);
        $isLocalTestingHost = app()->environment('testing') && in_array($host, ['localhost', '127.0.0.1'], true);

        if ($scheme !== 'https' && ! ($scheme === 'http' && $isLocalTestingHost)) {
            throw new MagentoPolicyViolationException('Magento base_url must use HTTPS.');
        }

        if ($relativePath === ''
            || str_contains($relativePath, '..')
            || str_contains(strtolower($relativePath), '%2e%2e')
            || str_contains($relativePath, '\\')
            || str_contains($relativePath, "\0")
            || str_contains($relativePath, '@')
            || str_contains($relativePath, '#')
            || str_contains($relativePath, '?')
            || str_contains($relativePath, '://')
        ) {
            throw new MagentoPolicyViolationException('Unsafe or malformed Magento REST endpoint path.');
        }

        $path = '/' . ltrim($relativePath, '/');
        if (! preg_match('#^/rest(?:/([a-zA-Z0-9_]{1,64}))?(/V1/.+)$#', $path, $matches)) {
            throw new MagentoPolicyViolationException(
                "Endpoint [{$path}] violates the strict Magento /rest/.../V1 read-only allowlist."
            );
        }

        $v1Path = $matches[2];
        $allowed = false;
        foreach (self::ALLOWED_V1_PATH_REGEXES as $regex) {
            if (preg_match($regex, $v1Path) === 1) {
                $allowed = true;
                break;
            }
        }

        if (! $allowed) {
            throw new MagentoPolicyViolationException(
                "Magento endpoint [{$v1Path}] is not permitted in the Phase 2 read-only catalog allowlist."
            );
        }

        $fullUrl = $normalizedBase . $path;
        if ($queryParams !== []) {
            $fullUrl .= '?' . http_build_query($queryParams);
        }

        $parsedBuilt = parse_url($fullUrl);
        if (! is_array($parsedBuilt)
            || strtolower((string) ($parsedBuilt['scheme'] ?? '')) !== $scheme
            || strtolower((string) ($parsedBuilt['host'] ?? '')) !== $host
            || ($parsedBuilt['port'] ?? null) !== ($parsedBase['port'] ?? null)
        ) {
            throw new MagentoPolicyViolationException('Built Magento URL failed origin-pinning verification.');
        }

        return $fullUrl;
    }

    /**
     * @param  list<string>|null  $allowedStoreCodes
     */
    public function validateStoreCode(?string $storeCode, ?array $allowedStoreCodes = null): string
    {
        $code = trim((string) ($storeCode ?? ''));
        if ($code === '') {
            $code = 'all';
        }

        if (preg_match('/^[a-zA-Z0-9_]{1,64}$/', $code) !== 1) {
            throw new MagentoPolicyViolationException('Invalid store_code format.');
        }

        if ($allowedStoreCodes !== null && $allowedStoreCodes !== []) {
            if (! in_array($code, $allowedStoreCodes, true)) {
                throw new MagentoPolicyViolationException(
                    "Store view [{$code}] is not permitted by customer operational policy."
                );
            }
        }

        return $code;
    }
}
