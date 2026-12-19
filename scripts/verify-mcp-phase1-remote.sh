#!/usr/bin/env bash
set -euo pipefail

if [[ -z "${FORGE_BASE_URL:-}" ]]; then
  echo "ERROR: FORGE_BASE_URL is required (e.g. https://app.technopathcommerce.com)." >&2
  exit 1
fi

BASE_URL="${FORGE_BASE_URL%/}"
SANDBOX_SLUG="${MCP_SANDBOX_SLUG:-mcp-diagnostic-sandbox}"
DISABLED_SLUG="${DISABLED_CLIENT_SLUG:-}"

echo "=== Verifying Forge Phase 1 MCP on ${BASE_URL} (sandbox=${SANDBOX_SLUG}) ==="

health_code="$(curl -sS -o /dev/null -w '%{http_code}' "${BASE_URL}/up")"
echo "1. GET /up -> HTTP ${health_code}"
[[ "${health_code}" == "200" ]]

prm_body="$(mktemp)"
trap 'rm -f "${prm_body}"' EXIT
prm_code="$(curl -sS -o "${prm_body}" -w '%{http_code}' "${BASE_URL}/.well-known/oauth-protected-resource/mcp/${SANDBOX_SLUG}")"
echo "2. GET /.well-known/oauth-protected-resource/mcp/${SANDBOX_SLUG} -> HTTP ${prm_code}"
[[ "${prm_code}" == "200" ]]
grep -q "${SANDBOX_SLUG}" "${prm_body}"

asm_body="$(mktemp)"
trap 'rm -f "${prm_body}" "${asm_body}"' EXIT
asm_code="$(curl -sS -o "${asm_body}" -w '%{http_code}' "${BASE_URL}/.well-known/oauth-authorization-server")"
echo "3. GET /.well-known/oauth-authorization-server -> HTTP ${asm_code}"
[[ "${asm_code}" == "200" ]]
grep -q "registration_endpoint" "${asm_body}"
grep -q "revocation_endpoint" "${asm_body}"

unauth_headers="$(mktemp)"
trap 'rm -f "${prm_body}" "${asm_body}" "${unauth_headers}"' EXIT
unauth_code="$(curl -sS -D "${unauth_headers}" -o /dev/null -w '%{http_code}' \
  -X POST "${BASE_URL}/mcp/${SANDBOX_SLUG}" \
  -H 'Content-Type: application/json' \
  -H 'Accept: application/json, text/event-stream' \
  -d '{"jsonrpc":"2.0","id":1,"method":"initialize","params":{"protocolVersion":"2025-11-25","capabilities":{},"clientInfo":{"name":"curl-smoke","version":"1.0"}}}')"
echo "4. Unauthenticated POST /mcp/${SANDBOX_SLUG} -> HTTP ${unauth_code}"
[[ "${unauth_code}" == "401" ]]
grep -iq "WWW-Authenticate" "${unauth_headers}"
grep -iq "resource_metadata" "${unauth_headers}"

evil_dcr_code="$(curl -sS -o /dev/null -w '%{http_code}' \
  -X POST "${BASE_URL}/oauth/register" \
  -H 'Content-Type: application/json' \
  -d '{"client_name":"UntrustedClient","redirect_uris":["https://evil.example/cb"],"token_endpoint_auth_method":"none"}')"
echo "5. DCR disallowed redirect URI POST /oauth/register -> HTTP ${evil_dcr_code}"
[[ "${evil_dcr_code}" == "400" || "${evil_dcr_code}" == "422" ]]

if [[ -n "${DISABLED_SLUG}" ]]; then
  disabled_code="$(curl -sS -o /dev/null -w '%{http_code}' "${BASE_URL}/.well-known/oauth-protected-resource/mcp/${DISABLED_SLUG}")"
  echo "6. Disabled customer PRM /mcp/${DISABLED_SLUG} -> HTTP ${disabled_code}"
  [[ "${disabled_code}" == "403" ]]
fi

echo "All read-only remote Phase 1 MCP checks passed."
