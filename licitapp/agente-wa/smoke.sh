#!/usr/bin/env bash
# Smoke test del agente-wa SIN teléfono: simula webhooks entrantes del puente y muestra la respuesta.
#
# Fase 1: el número decide la cuenta. Se prueban tres casos:
#   1) número registrado de una cuenta  -> responde con las oportunidades de ESA cuenta.
#   2) número registrado de otra cuenta -> responde con las suyas (aislamiento por cuenta).
#   3) número NO registrado             -> el agente IGNORA (sin respuesta: "ignorado": true).
#
# Requisitos:
#   - Agente levantado (npm start) con AGENTE_WA_TOKEN y LICITAPP_API_KEYS configurados.
#   - API v1 de Licitapp respondiendo con el mismo AGENTE_WA_TOKEN en su .env.
#   - Dos usuarios con whatsapp_phone y whatsapp_activo=1 en cuentas distintas (panel > Agente de WhatsApp).
#
# Uso:
#   FROM_A=56911111111 FROM_B=56922222222 FROM_NONE=56999999999 ./smoke.sh
#   (sin variables usa los valores de ejemplo de abajo; ajústalos a tus números registrados).
set -euo pipefail

PORT="${PORT:-8790}"
AGENTE_URL="${AGENTE_URL:-http://localhost:${PORT}}"
MSG="${MSG:-¿qué oportunidades tengo?}"

# Números de prueba (sobrescribibles por entorno). Deben coincidir con los registrados en el panel.
FROM_A="${FROM_A:-56911111111}"   # cuenta A (p. ej. Constructora Demo, account_id 2)
FROM_B="${FROM_B:-56922222222}"   # cuenta B (otra cuenta con perfil)
FROM_NONE="${FROM_NONE:-56999999999}"  # número no registrado

webhook() {
  local from="$1" text="$2" event
  event="smoke-$(date +%s)-$RANDOM"
  curl -s -X POST "${AGENTE_URL}/wa/webhook" \
    -H "Content-Type: application/json" \
    -H "X-WACRM-Event-Id: ${event}" \
    --data-binary @- <<JSON
{
  "session_id": "11111111-1111-1111-1111-111111111111",
  "event_type": "message.received",
  "data": {
    "from": "${from}",
    "contact_name": "Prueba Smoke",
    "type": "text",
    "text": "${text}",
    "message_id": "SMOKE-${RANDOM}",
    "timestamp": $(date +%s)
  }
}
JSON
  echo
}

echo "== Caso 1: número registrado de la cuenta A (${FROM_A}) -> responde con SUS oportunidades =="
webhook "${FROM_A}" "${MSG}"

echo "== Caso 2: número registrado de la cuenta B (${FROM_B}) -> responde con LAS SUYAS =="
webhook "${FROM_B}" "${MSG}"

echo "== Caso 3: número NO registrado (${FROM_NONE}) -> IGNORADO (sin respuesta) =="
webhook "${FROM_NONE}" "hola"

echo "== Listo. Revisa que los casos 1 y 2 traigan distinta 'cuenta' y que el caso 3 diga \"ignorado\": true. =="
