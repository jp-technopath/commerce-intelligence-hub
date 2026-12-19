<?php

namespace App\Http\Controllers\Mcp;

use App\Services\Mcp\McpUsageTracker;
use Defuse\Crypto\Crypto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Passport\Passport;
use Laravel\Passport\RefreshToken;
use Laravel\Passport\Token;
use League\OAuth2\Server\ResourceServer;
use Psr\Http\Message\ServerRequestInterface;

class McpOAuthRevokeController
{
    public function __construct(
        protected ResourceServer $resourceServer,
        protected McpUsageTracker $tracker,
    ) {
    }

    /**
     * RFC 7009 token revocation supporting both JWT access tokens and encrypted refresh tokens.
     */
    public function __invoke(Request $request, ServerRequestInterface $psrRequest): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:8192'],
            'token_type_hint' => ['nullable', 'string', 'in:access_token,refresh_token'],
        ]);

        $rawToken = $validated['token'];
        $revokedTokenId = null;
        $revokedRefreshTokenId = null;

        // 1. Try decoding as a signed Passport JWT access token.
        try {
            $bearerPsr = $psrRequest->withHeader('Authorization', 'Bearer ' . $rawToken);
            $validatedPsr = $this->resourceServer->validateAuthenticatedRequest($bearerPsr);
            $tokenId = $validatedPsr->getAttribute('oauth_access_token_id');
            if (is_string($tokenId) && $tokenId !== '') {
                $revokedTokenId = $tokenId;
            }
        } catch (\Throwable) {
            // Fall through to refresh token decryption check.
        }

        // 2. If not a valid active access token, try decrypting as a Passport refresh token.
        if ($revokedTokenId === null) {
            try {
                $encryptionKey = Passport::tokenEncryptionKey(app('encrypter'));
                $decrypted = Crypto::decryptWithPassword($rawToken, $encryptionKey);
                $payload = json_decode($decrypted, true);

                if (is_array($payload)) {
                    $revokedRefreshTokenId = is_string($payload['refresh_token_id'] ?? null)
                        ? $payload['refresh_token_id']
                        : null;
                    $revokedTokenId = is_string($payload['access_token_id'] ?? null)
                        ? $payload['access_token_id']
                        : null;
                }
            } catch (\Throwable) {
                // Per RFC 7009 Section 2.2, invalid/already-revoked tokens still return 200 OK.
            }
        }

        $oauthClientId = null;
        $userId = null;

        if ($revokedRefreshTokenId !== null) {
            RefreshToken::query()->whereKey($revokedRefreshTokenId)->update(['revoked' => true]);
        }

        if ($revokedTokenId !== null) {
            $tokenRecord = Token::query()->whereKey($revokedTokenId)->first();
            if ($tokenRecord) {
                $oauthClientId = $tokenRecord->client_id ? (string) $tokenRecord->client_id : null;
                $userId = $tokenRecord->user_id;
                $tokenRecord->revoke();
            }

            RefreshToken::query()
                ->where('access_token_id', $revokedTokenId)
                ->update(['revoked' => true]);
        }

        if ($revokedTokenId !== null || $revokedRefreshTokenId !== null) {
            $this->tracker->recordAuditEvent(
                eventType: 'oauth_token_revoked',
                status: 'revoked',
                httpStatus: 200,
                oauthClientId: $oauthClientId,
                tokenId: $revokedTokenId,
                params: [
                    'user_id' => $userId,
                    'refresh_token_revoked' => $revokedRefreshTokenId !== null,
                ],
                ipAddress: $request->ip(),
            );
        }

        return response()->json(['revoked' => true], 200);
    }
}
