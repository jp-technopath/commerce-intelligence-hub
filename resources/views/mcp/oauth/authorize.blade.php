<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="Cache-Control" content="no-store">
    <title>Authorize Forge MCP Connection</title>
    <style>
        body { font-family: ui-sans-serif, system-ui, -apple-system, sans-serif; background: #f8fafc; color: #0f172a; margin: 0; padding: 2rem; }
        .card { max-width: 560px; margin: 2rem auto; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 12px; padding: 2rem; box-shadow: 0 1px 3px rgba(0,0,0,0.06); }
        h1 { font-size: 1.25rem; margin: 0 0 0.5rem; }
        p.sub { color: #475569; font-size: 0.925rem; margin-top: 0; }
        .notice { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e3a8a; border-radius: 8px; padding: 0.875rem 1rem; font-size: 0.875rem; margin: 1.25rem 0; }
        .field { margin: 1.25rem 0; }
        label { display: block; font-weight: 600; margin-bottom: 0.5rem; font-size: 0.9rem; }
        select { width: 100%; padding: 0.625rem 0.75rem; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 0.95rem; background: #fff; }
        .locked-box { padding: 0.75rem 1rem; background: #f1f5f9; border: 1px solid #cbd5e1; border-radius: 8px; font-weight: 600; }
        .actions { display: flex; gap: 0.75rem; margin-top: 1.5rem; }
        button { padding: 0.625rem 1.25rem; border-radius: 8px; font-weight: 600; font-size: 0.925rem; cursor: pointer; border: 1px solid transparent; }
        button.approve { background: #0f172a; color: #ffffff; }
        button.deny { background: #ffffff; color: #475569; border-color: #cbd5e1; }
    </style>
</head>
<body>
    <div class="card">
        <h1>Authorize Forge MCP Connection</h1>
        <p class="sub">
            <strong>{{ $oauthClient->name }}</strong> is requesting diagnostic MCP access on behalf of
            <strong>{{ $user->email }}</strong>.
        </p>

        <div class="notice">
            Single-Customer Binding: The resulting OAuth token and refresh token will be cryptographically
            locked to the single customer workspace below and cannot access any other customer.
        </div>

        <form method="POST" action="{{ route('passport.authorizations.approve') }}">
            @csrf
            <input type="hidden" name="auth_token" value="{{ $authToken }}">

            <div class="field">
                <label for="forge_client_slug">Customer Workspace</label>
                @if ($lockedClient)
                    <input type="hidden" name="forge_client_slug" value="{{ $lockedClient->slug }}">
                    <div class="locked-box">{{ $lockedClient->name }} ({{ $lockedClient->slug }})</div>
                @else
                    <select id="forge_client_slug" name="forge_client_slug" required>
                        @foreach ($authorizedClients as $authorizedClient)
                            <option value="{{ $authorizedClient->slug }}">
                                {{ $authorizedClient->name }} ({{ $authorizedClient->slug }})
                            </option>
                        @endforeach
                    </select>
                @endif
            </div>

            <div class="actions">
                <button type="submit" class="approve">Authorize Single Customer</button>
            </div>
        </form>

        <form method="POST" action="{{ route('passport.authorizations.deny') }}">
            @csrf
            @method('DELETE')
            <input type="hidden" name="auth_token" value="{{ $authToken }}">
            <div class="actions">
                <button type="submit" class="deny">Cancel</button>
            </div>
        </form>
    </div>
</body>
</html>
