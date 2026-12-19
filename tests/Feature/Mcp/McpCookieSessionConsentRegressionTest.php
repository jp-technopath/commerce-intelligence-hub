<?php

namespace Tests\Feature\Mcp;

use App\Enums\ClientStatus;
use App\Models\Client;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRoleAssignment;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class McpCookieSessionConsentRegressionTest extends TestCase
{
    use RefreshDatabase;

    protected Client $sandbox;

    protected User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);

        $this->sandbox = Client::create([
            'name' => 'MCP Diagnostic Sandbox',
            'slug' => 'mcp-diagnostic-sandbox',
            'status' => ClientStatus::Active->value,
            'mcp_enabled' => true,
            'is_internal' => true,
            'monitoring_config' => ['is_synthetic_fixture' => true],
        ]);

        $this->operator = User::factory()->create([
            'name' => 'JP Operator',
            'email' => 'jp@technopath.co',
            'is_admin' => true,
        ]);

        $role = Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->firstOrFail();

        UserRoleAssignment::create([
            'user_id' => $this->operator->id,
            'role_id' => $role->id,
            'client_id' => $this->sandbox->id,
            'is_active' => true,
        ]);

        Route::middleware('web')->get('/_test/login-cookie-session/{userId}', function (Request $request, int $userId) {
            $user = User::query()->findOrFail($userId);
            auth('web')->login($user);

            if ($request->boolean('with_filament_noise')) {
                $request->session()->put([
                    'url.intended' => '/oauth/authorize?stale=1',
                    'dashboard.selectedClientId' => 1,
                    'dashboard.period' => '30',
                    'filament.notifications' => [
                        ['id' => 'n1', 'title' => 'Synced', 'body' => str_repeat('x', 800)],
                    ],
                ]);
            }

            return response('ok');
        });
    }

    public function test_cookie_session_driver_keeps_consent_set_cookie_under_rfc6265_limit_and_completes_approval_end_to_end(): void
    {
        config([
            'session.driver' => 'cookie',
            'cache.default' => 'database',
            'mcp.allow_external_customers' => false,
        ]);

        $oauthClientId = $this->registerDcrClient('Codex', 'http://127.0.0.1:58050/callback/7QrciKhSxCsK');
        $verifier = bin2hex(random_bytes(32));
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        $authorizeQuery = http_build_query([
            'client_id' => $oauthClientId,
            'redirect_uri' => 'http://127.0.0.1:58050/callback/7QrciKhSxCsK',
            'response_type' => 'code',
            'scope' => 'mcp:use mcp:client:mcp-diagnostic-sandbox',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => str_repeat('s', 48),
        ]);

        $cookieJar = $this->loginWithCookieSession($this->operator, withFilamentNoise: true);

        $consentResp = $this->withUnencryptedCookies($cookieJar)
            ->get('/oauth/authorize?' . $authorizeQuery);

        $consentResp->assertStatus(200);
        $this->assertStringContainsString('no-store', (string) $consentResp->headers->get('Cache-Control'));

        foreach ($consentResp->headers->getCookies() as $cookie) {
            $wireLength = strlen($cookie->getName() . '=' . rawurlencode((string) $cookie->getValue()));
            $this->assertLessThan(3500, $wireLength, "Cookie [{$cookie->getName()}] exceeded 3500B ({$wireLength}B), risking RFC 6265 4096B browser rejection.");
        }

        $this->mergeCookiesStrictRfc6265($cookieJar, $consentResp);
        $this->app['auth']->forgetGuards();

        $authToken = $this->extractHiddenInput((string) $consentResp->getContent(), 'auth_token');
        $csrfToken = $this->extractHiddenInput((string) $consentResp->getContent(), '_token');

        $approveResp = $this->withUnencryptedCookies($cookieJar)
            ->post('/oauth/authorize', [
                '_token' => $csrfToken,
                'auth_token' => $authToken,
                'forge_client_slug' => 'mcp-diagnostic-sandbox',
            ]);

        $approveResp->assertStatus(302);
        $location = (string) $approveResp->headers->get('Location');
        $this->assertStringStartsWith('http://127.0.0.1:58050/callback/7QrciKhSxCsK?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $callbackParams);
        $this->assertArrayHasKey('code', $callbackParams);
        $this->assertSame(str_repeat('s', 48), $callbackParams['state'] ?? null);

        $tokenResp = $this->post('/oauth/token', [
            'grant_type' => 'authorization_code',
            'client_id' => $oauthClientId,
            'redirect_uri' => 'http://127.0.0.1:58050/callback/7QrciKhSxCsK',
            'code' => $callbackParams['code'],
            'code_verifier' => $verifier,
        ])->assertStatus(200);

        $accessToken = (string) $tokenResp->json('access_token');

        $this->withToken($accessToken)
            ->postJson('/mcp/mcp-diagnostic-sandbox', [
                'jsonrpc' => '2.0',
                'id' => 1,
                'method' => 'tools/call',
                'params' => ['name' => 'ping', 'arguments' => ['echo' => 'cookie-ok']],
            ])
            ->assertStatus(200)
            ->assertJsonPath('result.structuredContent.ok', true);

        $this->withToken($accessToken)
            ->postJson('/mcp/mcp-diagnostic-sandbox', [
                'jsonrpc' => '2.0',
                'id' => 2,
                'method' => 'tools/call',
                'params' => ['name' => 'who_am_i', 'arguments' => []],
            ])
            ->assertStatus(200)
            ->assertJsonPath('result.structuredContent.client.slug', 'mcp-diagnostic-sandbox');
    }

    public function test_missing_tampered_replayed_or_cross_session_auth_token_is_rejected_with_403(): void
    {
        config([
            'session.driver' => 'cookie',
            'cache.default' => 'database',
            'mcp.allow_external_customers' => false,
        ]);

        $oauthClientId = $this->registerDcrClient('Claude', 'https://claude.ai/api/mcp/auth_callback');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '=');
        $query = http_build_query([
            'client_id' => $oauthClientId,
            'redirect_uri' => 'https://claude.ai/api/mcp/auth_callback',
            'response_type' => 'code',
            'scope' => 'mcp:use mcp:client:mcp-diagnostic-sandbox',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'sec-state-1',
        ]);

        $jarA = $this->loginWithCookieSession($this->operator);

        // 1. Missing auth_token -> 403
        $c1 = $this->withUnencryptedCookies($jarA)->get('/oauth/authorize?' . $query)->assertStatus(200);
        $this->mergeCookiesStrictRfc6265($jarA, $c1);
        $csrf1 = $this->extractHiddenInput((string) $c1->getContent(), '_token');
        $this->withUnencryptedCookies($jarA)
            ->post('/oauth/authorize', [
                '_token' => $csrf1,
                'forge_client_slug' => 'mcp-diagnostic-sandbox',
            ])
            ->assertStatus(403);

        // 2. Tampered auth_token -> 403
        $c2 = $this->withUnencryptedCookies($jarA)->get('/oauth/authorize?' . $query)->assertStatus(200);
        $this->mergeCookiesStrictRfc6265($jarA, $c2);
        $csrf2 = $this->extractHiddenInput((string) $c2->getContent(), '_token');
        $this->withUnencryptedCookies($jarA)
            ->post('/oauth/authorize', [
                '_token' => $csrf2,
                'auth_token' => str_repeat('Z', 40),
                'forge_client_slug' => 'mcp-diagnostic-sandbox',
            ])
            ->assertStatus(403);

        // 3. Valid single-use approval succeeds (302), then replay returns 403
        $c3 = $this->withUnencryptedCookies($jarA)->get('/oauth/authorize?' . $query)->assertStatus(200);
        $this->mergeCookiesStrictRfc6265($jarA, $c3);
        $token3 = $this->extractHiddenInput((string) $c3->getContent(), 'auth_token');
        $csrf3 = $this->extractHiddenInput((string) $c3->getContent(), '_token');

        $approveA = $this->withUnencryptedCookies($jarA)
            ->post('/oauth/authorize', [
                '_token' => $csrf3,
                'auth_token' => $token3,
                'forge_client_slug' => 'mcp-diagnostic-sandbox',
            ]);
        $approveA->assertStatus(302);
        $this->mergeCookiesStrictRfc6265($jarA, $approveA);

        $this->withUnencryptedCookies($jarA)
            ->post('/oauth/authorize', [
                '_token' => $csrf3,
                'auth_token' => $token3,
                'forge_client_slug' => 'mcp-diagnostic-sandbox',
            ])
            ->assertStatus(403);

        // 4. Cross-session auth_token from session A submitted inside session B -> 403
        $freshConsentA = $this->withUnencryptedCookies($jarA)->get('/oauth/authorize?' . $query)->assertStatus(200);
        $this->mergeCookiesStrictRfc6265($jarA, $freshConsentA);
        $freshTokenA = $this->extractHiddenInput((string) $freshConsentA->getContent(), 'auth_token');
        $this->app['auth']->forgetGuards();

        $otherOperator = User::factory()->create(['email' => 'other@technopath.co', 'is_admin' => true]);
        $role = Role::where('name', Role::ROLE_CUSTOMER_ADMIN)->firstOrFail();
        UserRoleAssignment::create([
            'user_id' => $otherOperator->id,
            'role_id' => $role->id,
            'client_id' => $this->sandbox->id,
            'is_active' => true,
        ]);

        $jarB = $this->loginWithCookieSession($otherOperator);
        $consentB = $this->withUnencryptedCookies($jarB)->get('/oauth/authorize?' . $query)->assertStatus(200);
        $this->mergeCookiesStrictRfc6265($jarB, $consentB);
        $csrfB = $this->extractHiddenInput((string) $consentB->getContent(), '_token');

        $this->withUnencryptedCookies($jarB)
            ->post('/oauth/authorize', [
                '_token' => $csrfB,
                'auth_token' => $freshTokenA,
                'forge_client_slug' => 'mcp-diagnostic-sandbox',
            ])
            ->assertStatus(403);
    }

    public function test_concurrent_consent_tabs_in_same_cookie_session_both_work_once_and_cannot_replay(): void
    {
        config([
            'session.driver' => 'cookie',
            'cache.default' => 'database',
            'mcp.allow_external_customers' => false,
        ]);

        $oauthClientId = $this->registerDcrClient('ChatGPT', 'https://chatgpt.com/connector_platform_oauth_redirect');
        $challenge = rtrim(strtr(base64_encode(hash('sha256', str_repeat('t', 64), true)), '+/', '-_'), '=');

        $query1 = http_build_query([
            'client_id' => $oauthClientId,
            'redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect',
            'response_type' => 'code',
            'scope' => 'mcp:use mcp:client:mcp-diagnostic-sandbox',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'tab-1',
        ]);

        $query2 = http_build_query([
            'client_id' => $oauthClientId,
            'redirect_uri' => 'https://chatgpt.com/connector_platform_oauth_redirect',
            'response_type' => 'code',
            'scope' => 'mcp:use mcp:client:mcp-diagnostic-sandbox',
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => 'tab-2',
        ]);

        $jar = $this->loginWithCookieSession($this->operator);

        $tab1 = $this->withUnencryptedCookies($jar)->get('/oauth/authorize?' . $query1)->assertStatus(200);
        $this->mergeCookiesStrictRfc6265($jar, $tab1);
        $token1 = $this->extractHiddenInput((string) $tab1->getContent(), 'auth_token');
        $csrf1 = $this->extractHiddenInput((string) $tab1->getContent(), '_token');

        $tab2 = $this->withUnencryptedCookies($jar)->get('/oauth/authorize?' . $query2)->assertStatus(200);
        $this->mergeCookiesStrictRfc6265($jar, $tab2);
        $token2 = $this->extractHiddenInput((string) $tab2->getContent(), 'auth_token');
        $csrf2 = $this->extractHiddenInput((string) $tab2->getContent(), '_token');

        $this->assertNotSame($token1, $token2);

        // Approve Tab 1 even after Tab 2 loaded.
        $approve1 = $this->withUnencryptedCookies($jar)
            ->post('/oauth/authorize', [
                '_token' => $csrf1,
                'auth_token' => $token1,
                'forge_client_slug' => 'mcp-diagnostic-sandbox',
            ]);
        $approve1->assertStatus(302);
        $this->assertStringContainsString('code=', (string) $approve1->headers->get('Location'));
        $this->mergeCookiesStrictRfc6265($jar, $approve1);

        // Tab 2 still works once (deny).
        $deny2 = $this->withUnencryptedCookies($jar)
            ->delete('/oauth/authorize', [
                '_token' => $csrf2,
                'auth_token' => $token2,
            ]);
        $deny2->assertStatus(302);
        $this->assertStringContainsString('error=access_denied', (string) $deny2->headers->get('Location'));
        $this->mergeCookiesStrictRfc6265($jar, $deny2);

        // Replaying either token fails with 403.
        $this->withUnencryptedCookies($jar)
            ->post('/oauth/authorize', [
                '_token' => $csrf1,
                'auth_token' => $token1,
                'forge_client_slug' => 'mcp-diagnostic-sandbox',
            ])
            ->assertStatus(403);

        $this->withUnencryptedCookies($jar)
            ->delete('/oauth/authorize', [
                '_token' => $csrf2,
                'auth_token' => $token2,
            ])
            ->assertStatus(403);
    }

    /**
     * @return array<string, string>
     */
    protected function loginWithCookieSession(User $user, bool $withFilamentNoise = false): array
    {
        $jar = [];
        $resp = $this->get('/_test/login-cookie-session/' . $user->id . ($withFilamentNoise ? '?with_filament_noise=1' : ''))
            ->assertStatus(200);
        $this->mergeCookiesStrictRfc6265($jar, $resp);
        $this->app['auth']->forgetGuards();

        return $jar;
    }

    protected function registerDcrClient(string $name, string $redirectUri): string
    {
        $reg = $this->postJson('/oauth/register', [
            'client_name' => $name,
            'redirect_uris' => [$redirectUri],
            'token_endpoint_auth_method' => 'none',
        ])->assertStatus(201);

        return (string) $reg->json('client_id');
    }

    protected function extractHiddenInput(string $html, string $name): string
    {
        preg_match('/name="' . preg_quote($name, '/') . '"\s+value="([^"]+)"/', $html, $matches);
        $this->assertNotEmpty($matches[1] ?? null, "Expected hidden input [{$name}] in HTML.");

        return (string) $matches[1];
    }

    /**
     * Mimic strict RFC 6265 browser cookie persistence: any Set-Cookie > 4096 bytes is discarded.
     *
     * @param  array<string, string>  $jar
     */
    protected function mergeCookiesStrictRfc6265(array &$jar, TestResponse $response): void
    {
        foreach ($response->headers->getCookies() as $cookie) {
            $wireLength = strlen($cookie->getName() . '=' . rawurlencode((string) $cookie->getValue()));
            if ($wireLength > 4096) {
                continue;
            }

            if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < time()) {
                unset($jar[$cookie->getName()]);
            } else {
                $jar[$cookie->getName()] = (string) $cookie->getValue();
            }
        }
    }
}
