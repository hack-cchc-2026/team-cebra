#!/usr/bin/env bash
# Corre el smoke de Fase 2 contra el backend PHP y DeepSeek de verdad (sin teléfono).
#
# Prepara, por fuera de este script:
#   - Backend PHP: php -S 127.0.0.1:8096 -t public  (con AGENTE_WA_TOKEN en el entorno).
#   - Una api key personal con cuentas:escribir para la cuenta de prueba (ver README, "Smoke Fase 2").
#
# Variables (con valores por defecto para el entorno de dev de este repo):
#   SMOKE_API_BASE, SMOKE_TOKEN, SMOKE_ACCOUNT_ID, SMOKE_CODIGO, SMOKE_NUMERO, SMOKE_USUARIO_ID
#   SMOKE_FIXTURES  (JSON {key,codigo,usuario_id}; por defecto /tmp/smoke_fixtures.json)
#   DEEPSEEK_ENV_FILE (archivo .env de Fase 1 de donde se lee DEEPSEEK_API_KEY SIN imprimirla)
set -euo pipefail
cd "$(dirname "$0")"

FIXTURES="${SMOKE_FIXTURES:-/tmp/smoke_fixtures.json}"
API_BASE="${SMOKE_API_BASE:-http://127.0.0.1:8096}"
TOKEN="${SMOKE_TOKEN:-smoke-agente-wa-fase2-token}"
ACCOUNT_ID="${SMOKE_ACCOUNT_ID:-1}"
NUMERO="${SMOKE_NUMERO:-56900000001}"
DEEPSEEK_ENV_FILE="${DEEPSEEK_ENV_FILE:-../../../wt-agente-wa-fase1/licitapp/agente-wa/.env}"

KEY="$(/Applications/XAMPP/xamppfiles/bin/php -r '$f=json_decode(file_get_contents($argv[1]),true); echo $f["key"];' "$FIXTURES")"
CODIGO="${SMOKE_CODIGO:-$(/Applications/XAMPP/xamppfiles/bin/php -r '$f=json_decode(file_get_contents($argv[1]),true); echo $f["codigo"];' "$FIXTURES")}"
USUARIO_ID="${SMOKE_USUARIO_ID:-$(/Applications/XAMPP/xamppfiles/bin/php -r '$f=json_decode(file_get_contents($argv[1]),true); echo $f["usuario_id"]??2;' "$FIXTURES")}"

# Lee DEEPSEEK_API_KEY del .env de Fase 1 sin imprimirla.
if [ -z "${DEEPSEEK_API_KEY:-}" ] && [ -f "$DEEPSEEK_ENV_FILE" ]; then
  DEEPSEEK_API_KEY="$(grep -E '^DEEPSEEK_API_KEY=' "$DEEPSEEK_ENV_FILE" | head -1 | cut -d= -f2-)"
fi

LLM_PROVIDER=deepseek \
DEEPSEEK_API_KEY="${DEEPSEEK_API_KEY:-}" \
LICITAPP_API_BASE="$API_BASE" \
LICITAPP_API_KEYS="{\"$ACCOUNT_ID\":\"$KEY\"}" \
AGENTE_WA_TOKEN="$TOKEN" \
SEND_MODE=dry \
ALERTA_POLLER_MINUTOS=0 \
SMOKE_CODIGO="$CODIGO" \
SMOKE_ACCOUNT_ID="$ACCOUNT_ID" \
SMOKE_NUMERO="$NUMERO" \
SMOKE_USUARIO_ID="$USUARIO_ID" \
/usr/local/bin/node smoke-fase2.mjs
