#!/usr/bin/env bash
set -euo pipefail

BASE_URL="${BASE_URL:-http://localhost:8081}"
USER_REF="${USER_REF:-marcus-user-demo}"
PROVIDER_PATH="/mcp/index.php/providers/salesforce"

CONTACT_ID="${CONTACT_ID:-003fn000002t8OHAAY}"

SECRET="$(docker compose exec oauth bash -lc 'printenv TOKEN_SERVICE_SHARED_SECRET' | tr -d '\r\n')"
hdr=(-H "Content-Type: application/json" -H "X-Internal-Auth: $SECRET")

echo "== Log call (basic) =="
curl -sS -X POST "${hdr[@]}" "$BASE_URL$PROVIDER_PATH/activities" \
  -d @<(cat <<JSON
{
  "user": "$USER_REF",
  "contact_id": "$CONTACT_ID",
  "disposition": "Left Voicemail",
  "duration_seconds": 33,
  "activity_date": "2025-09-17",
  "called_number": "555-1212"
}
JSON
) | jq

echo "== Log call (alias fields + template) =="
docker compose exec oauth bash -lc 'grep -q MCP_SUBJECT_TEMPLATE /etc/apache2/envvars || (echo "export MCP_SUBJECT_TEMPLATE=Marcus Call: {disposition} ({duration}s)" >> /etc/apache2/envvars && apachectl -k graceful)' >/dev/null

curl -sS -X POST "${hdr[@]}" "$BASE_URL$PROVIDER_PATH/activities" \
  -d @<(cat <<JSON
{
  "user": "$USER_REF",
  "who_id": "$CONTACT_ID",
  "call_disposition": "Appointment Set",
  "call_duration": 90
}
JSON
) | jq

echo "== Negative (missing target) =="
curl -i -sS -X POST "${hdr[@]}" "$BASE_URL$PROVIDER_PATH/activities" \
  -d '{"user":"'"$USER_REF"'","disposition":"Dropped"}' | sed -n '1,10p'

echo "== WRITE smoke complete ✅ =="
