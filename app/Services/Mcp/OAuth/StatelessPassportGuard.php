<?php

namespace App\Services\Mcp\OAuth;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Laravel\Passport\Guards\TokenGuard;

class StatelessPassportGuard extends TokenGuard
{
    /**
     * Always clear cached user/client state when a new HTTP request binds
     * (prevents stale Bearer token reuse across multi-request worker/test lifecycles).
     */
    public function setRequest(Request $request): static
    {
        $this->user = null;
        $this->client = null;

        return parent::setRequest($request);
    }

    /**
     * Disable session-cookie / TransientToken fallback on MCP API routes;
     * require a cryptographically verified Bearer JWT access token.
     */
    protected function authenticateViaCookie(): ?Authenticatable
    {
        return null;
    }
}
