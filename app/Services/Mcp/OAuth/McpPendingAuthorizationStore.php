<?php

namespace App\Services\Mcp\OAuth;

use App\Models\User;
use Illuminate\Contracts\Cache\Repository as CacheRepository;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Laravel\Passport\Exceptions\InvalidAuthTokenException;
use League\OAuth2\Server\RequestTypes\AuthorizationRequestInterface;

class McpPendingAuthorizationStore
{
    public const TTL_SECONDS = 600;

    protected const CACHE_PREFIX = 'mcp:oauth:pending:';

    protected const MAX_SESSION_TOKENS = 3;

    /**
     * Store the serialized OAuth AuthorizationRequest server-side and bind a compact
     * single-use authToken to the user's HTTP session (safe under CookieSessionHandler).
     */
    public function store(
        Request $request,
        User $user,
        AuthorizationRequestInterface $authRequest,
        ?string $lockedClientSlug,
    ): string {
        $authToken = Str::random(40);
        $now = now()->getTimestamp();

        $session = $request->session();

        // Purge large or transient keys before adding the new authToken so encrypted
        // session cookies (CookieSessionHandler) always stay well below RFC 6265's 4 KB cap.
        $session->forget(['authRequest', 'mcp_oauth_locked_client_slug', 'url.intended']);

        if (strlen(serialize($session->all())) > 800) {
            $session->forget('filament.notifications');
        }

        $tokens = $this->pruneSessionTokens($session->get('mcp_auth_tokens', []), $now);
        $tokens[$authToken] = $now;

        if (count($tokens) > self::MAX_SESSION_TOKENS) {
            asort($tokens);
            $tokens = array_slice($tokens, -self::MAX_SESSION_TOKENS, self::MAX_SESSION_TOKENS, true);
        }

        $session->put('authToken', $authToken);
        $session->put('mcp_auth_tokens', $tokens);

        $payload = json_encode([
            'auth_token' => $authToken,
            'user_id' => (int) $user->getAuthIdentifier(),
            'csrf_hmac' => $this->csrfHmac($request),
            'locked_client_slug' => $lockedClientSlug,
            'serialized_auth_request' => serialize($authRequest),
            'issued_at' => $now,
        ], JSON_THROW_ON_ERROR);

        $this->cacheStore()->put(
            self::CACHE_PREFIX . $authToken,
            Crypt::encryptString($payload),
            now()->addSeconds(self::TTL_SECONDS),
        );

        return $authToken;
    }

    /**
     * Validate and atomically consume the pending OAuth authorization request.
     *
     * @return array{0: AuthorizationRequestInterface, 1: ?string}
     *
     * @throws \Laravel\Passport\Exceptions\InvalidAuthTokenException
     */
    public function consume(Request $request, User $user): array
    {
        $session = $request->session();

        if ($request->isNotFilled('auth_token')) {
            $session->forget(['authToken', 'mcp_auth_tokens']);

            throw InvalidAuthTokenException::different();
        }

        $submittedToken = (string) $request->input('auth_token');
        $now = now()->getTimestamp();

        $sessionAuthToken = $session->get('authToken');
        $tokens = $this->pruneSessionTokens($session->get('mcp_auth_tokens', []), $now);

        $matchedInPrimary = is_string($sessionAuthToken) && $sessionAuthToken !== '' && hash_equals($sessionAuthToken, $submittedToken);
        $matchedKey = null;

        foreach (array_keys($tokens) as $candidate) {
            if (hash_equals((string) $candidate, $submittedToken)) {
                $matchedKey = (string) $candidate;
                break;
            }
        }

        if (! $matchedInPrimary && $matchedKey === null) {
            $session->forget(['authToken', 'mcp_auth_tokens']);
            $this->cacheStore()->forget(self::CACHE_PREFIX . $submittedToken);

            throw InvalidAuthTokenException::different();
        }

        if ($matchedKey !== null) {
            unset($tokens[$matchedKey]);
        }

        if ($tokens !== []) {
            $session->put('mcp_auth_tokens', $tokens);
            if ($matchedInPrimary) {
                $session->put('authToken', (string) array_key_last($tokens));
            }
        } else {
            $session->forget(['authToken', 'mcp_auth_tokens']);
        }

        $encrypted = $this->cacheStore()->pull(self::CACHE_PREFIX . $submittedToken);
        if (! is_string($encrypted) || $encrypted === '') {
            throw InvalidAuthTokenException::different();
        }

        try {
            $decoded = json_decode(Crypt::decryptString($encrypted), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            throw InvalidAuthTokenException::different();
        }

        if (
            ! is_array($decoded)
            || ! is_string($decoded['auth_token'] ?? null)
            || ! hash_equals($decoded['auth_token'], $submittedToken)
            || (int) ($decoded['user_id'] ?? 0) !== (int) $user->getAuthIdentifier()
            || ! is_string($decoded['csrf_hmac'] ?? null)
            || ! hash_equals($decoded['csrf_hmac'], $this->csrfHmac($request))
            || ! is_string($decoded['serialized_auth_request'] ?? null)
        ) {
            throw InvalidAuthTokenException::different();
        }

        $authRequest = @unserialize($decoded['serialized_auth_request'], [
            'allowed_classes' => [
                \League\OAuth2\Server\RequestTypes\AuthorizationRequest::class,
                \Laravel\Passport\Bridge\Client::class,
                \Laravel\Passport\Bridge\Scope::class,
                \Laravel\Passport\Bridge\User::class,
            ],
        ]);

        if (! $authRequest instanceof AuthorizationRequestInterface) {
            throw InvalidAuthTokenException::different();
        }

        $lockedSlug = is_string($decoded['locked_client_slug'] ?? null) && $decoded['locked_client_slug'] !== ''
            ? $decoded['locked_client_slug']
            : null;

        return [$authRequest, $lockedSlug];
    }

    /**
     * @param  mixed  $rawTokens
     * @return array<string, int>
     */
    protected function pruneSessionTokens(mixed $rawTokens, int $now): array
    {
        if (! is_array($rawTokens)) {
            return [];
        }

        $pruned = [];
        foreach ($rawTokens as $token => $issuedAt) {
            if (is_string($token) && $token !== '' && is_numeric($issuedAt) && ($now - (int) $issuedAt) <= self::TTL_SECONDS) {
                $pruned[$token] = (int) $issuedAt;
            }
        }

        return $pruned;
    }

    protected function csrfHmac(Request $request): string
    {
        return hash_hmac('sha256', (string) $request->session()->token(), (string) config('app.key'));
    }

    protected function cacheStore(): CacheRepository
    {
        if (config('cache.stores.database') !== null) {
            try {
                $connection = config('cache.stores.database.connection');
                $table = (string) config('cache.stores.database.table', 'cache');
                if (Schema::connection($connection)->hasTable($table)) {
                    return Cache::store('database');
                }
            } catch (\Throwable) {
                // Fall back to default cache store when DB cache table is unavailable.
            }
        }

        return Cache::store();
    }
}
