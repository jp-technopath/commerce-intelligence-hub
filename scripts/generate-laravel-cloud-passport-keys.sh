#!/usr/bin/env bash
set -euo pipefail

OUTPUT_FILE="${1:-/tmp/forge-laravel-cloud-passport-keys.env}"
TMP_DIR="$(mktemp -d)"
chmod 0700 "${TMP_DIR}"
trap 'rm -rf "${TMP_DIR}"' EXIT

openssl genpkey -algorithm RSA -pkeyopt rsa_keygen_bits:4096 -out "${TMP_DIR}/oauth-private.key" >/dev/null 2>&1
openssl rsa -pubout -in "${TMP_DIR}/oauth-private.key" -out "${TMP_DIR}/oauth-public.key" >/dev/null 2>&1

PRIV_B64="$(base64 < "${TMP_DIR}/oauth-private.key" | tr -d '\n')"
PUB_B64="$(base64 < "${TMP_DIR}/oauth-public.key" | tr -d '\n')"

umask 0177
cat > "${OUTPUT_FILE}" <<EOF
PASSPORT_PRIVATE_KEY="base64:${PRIV_B64}"
PASSPORT_PUBLIC_KEY="base64:${PUB_B64}"
EOF
chmod 0600 "${OUTPUT_FILE}"

echo "Generated 4096-bit RSA Passport keys in ${OUTPUT_FILE} (mode 0600)."
echo "Copy PASSPORT_PRIVATE_KEY and PASSPORT_PUBLIC_KEY into Laravel Cloud Environment Variables, then securely delete ${OUTPUT_FILE}."
