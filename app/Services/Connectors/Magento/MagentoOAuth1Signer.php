<?php

namespace App\Services\Connectors\Magento;

/**
 * RFC 5849 OAuth 1.0a HMAC-SHA256 signer for Adobe Commerce / Magento 2 REST APIs
 * when standalone integration bearer tokens are disabled (Magento 2.4.4+ default).
 */
class MagentoOAuth1Signer
{
    public function buildAuthorizationHeader(
        string $httpMethod,
        string $fullUrl,
        string $consumerKey,
        string $consumerSecret,
        string $accessToken,
        string $accessTokenSecret,
        ?int $timestamp = null,
        ?string $nonce = null,
    ): string {
        $parsed = parse_url($fullUrl);
        if (! is_array($parsed) || empty($parsed['scheme']) || empty($parsed['host'])) {
            throw new \InvalidArgumentException('Cannot sign malformed Magento URL.');
        }

        $scheme = strtolower((string) $parsed['scheme']);
        $host = strtolower((string) $parsed['host']);
        $port = isset($parsed['port']) ? (int) $parsed['port'] : null;
        $path = (string) ($parsed['path'] ?? '/');

        $isDefaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
        $authority = ($port !== null && ! $isDefaultPort) ? "{$host}:{$port}" : $host;
        $baseUri = "{$scheme}://{$authority}{$path}";

        $oauthParams = [
            'oauth_consumer_key' => $consumerKey,
            'oauth_nonce' => $nonce ?? bin2hex(random_bytes(16)),
            'oauth_signature_method' => 'HMAC-SHA256',
            'oauth_timestamp' => (string) ($timestamp ?? time()),
            'oauth_token' => $accessToken,
            'oauth_version' => '1.0',
        ];

        $signaturePairs = [];
        foreach ($oauthParams as $k => $v) {
            $signaturePairs[] = [rawurlencode($k), rawurlencode($v)];
        }

        $rawQuery = (string) ($parsed['query'] ?? '');
        if ($rawQuery !== '') {
            foreach (explode('&', $rawQuery) as $segment) {
                if ($segment === '') {
                    continue;
                }
                $eqPos = strpos($segment, '=');
                if ($eqPos === false) {
                    $k = rawurldecode($segment);
                    $v = '';
                } else {
                    $k = rawurldecode(substr($segment, 0, $eqPos));
                    $v = rawurldecode(substr($segment, $eqPos + 1));
                }
                $signaturePairs[] = [rawurlencode($k), rawurlencode($v)];
            }
        }

        usort($signaturePairs, static function (array $a, array $b): int {
            $cmp = strcmp($a[0], $b[0]);

            return $cmp !== 0 ? $cmp : strcmp($a[1], $b[1]);
        });

        $normalizedParams = implode('&', array_map(
            static fn (array $pair): string => "{$pair[0]}={$pair[1]}",
            $signaturePairs,
        ));

        $baseString = strtoupper(trim($httpMethod))
            . '&' . rawurlencode($baseUri)
            . '&' . rawurlencode($normalizedParams);

        $signingKey = rawurlencode($consumerSecret) . '&' . rawurlencode($accessTokenSecret);
        $signature = base64_encode(hash_hmac('sha256', $baseString, $signingKey, true));

        $headerParams = $oauthParams;
        $headerParams['oauth_signature'] = $signature;
        ksort($headerParams);

        $parts = [];
        foreach ($headerParams as $k => $v) {
            $parts[] = rawurlencode($k) . '="' . rawurlencode($v) . '"';
        }

        return 'OAuth ' . implode(', ', $parts);
    }
}
