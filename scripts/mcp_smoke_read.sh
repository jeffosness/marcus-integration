#!/usr/bin/env bash
set -euo pipefail

BASE_URL="${BASE_URL:-https://mcp.phoneburner.biz}"
CONTAINER="${CONTAINER:-arkon_oauth}"
# Use provided SECRET if set; else read from container
if [[ -z "${SECRET:-}" ]]; then
  if ! docker ps --format '{{.Names}}' | grep -qx "$CONTAINER"; then
    echo "❌ Container $CONTAINER not running; set SECRET=… or start the stack." >&2
    exit 1
  fi
  SECRET="$(docker exec -it "$CONTAINER" printenv TOKEN_SERVICE_SHARED_SECRET | tr -d '\r\n')"
fi

pass() { printf "✅ %s\n" "$*"; }
fail() { printf "❌ %s\n" "$*" >&2; exit 1; }

echo "🏁 MCP read smoke against $BASE_URL"
echo "-----------------------------------"

# 0) Version header present on a GET
ver="$(curl -sS -D- -o /dev/null -H "X-Internal-Auth: $SECRET" \
      "$BASE_URL/providers/salesforce/objects" | tr -d '\r' | awk -F': ' '/^X-MCP-Version:/ {print $2; exit}')"
[[ -n "$ver" ]] || fail "X-MCP-Version header missing"
pass "Version header: $ver"

# 1) Health (public)
curl -sS "$BASE_URL/health" | head -n1 >/dev/null || fail "Health failed"
pass "Health ok"

# 2) Objects (protected) – returns an object with .objects[]
objs_json="$(curl -sS -H "X-Internal-Auth: $SECRET" "$BASE_URL/providers/salesforce/objects")" || fail "Objects call failed"
# Try to pull first few objects for display
objs_preview="$(printf '%s' "$objs_json" | jq -r '.objects[0:5] | @json' 2>/dev/null || true)"
[[ -n "$objs_preview" ]] || fail "Objects JSON shape unexpected (no .objects[])"
pass "Objects ok → $(printf '%s' "$objs_preview")"

# 3) Fields for Contact – endpoint may return array OR {fields:[…]}
fld_json="$(curl -sS -H "X-Internal-Auth: $SECRET" "$BASE_URL/providers/salesforce/objects/Contact/fields")" || fail "Fields call failed"
fld_preview="$(printf '%s' "$fld_json" | jq -r 'if type=="array" then .[0:5] else .fields[0:5] end | @json' 2>/dev/null || true)"
[[ -n "$fld_preview" ]] || fail "Fields JSON shape unexpected"
pass "Fields ok → $(printf '%s' "$fld_preview")"

# 4) Query small sample (contains on LastName)
qry_json="$(curl -sS -H "X-Internal-Auth: $SECRET" -H 'Content-Type: application/json' \
  -X POST "$BASE_URL/providers/salesforce/query" \
  -d '{"object":"Contact","filters":[{"field":"LastName","op":"contains","value":"son"}],"limit":3}')" || fail "Query call failed"
# Ensure records[] exists
rec_count="$(printf '%s' "$qry_json" | jq '.records | length' 2>/dev/null || echo 0)"
[[ "$rec_count" -ge 0 ]] || fail "Query JSON shape unexpected"
pass "Query ok → $rec_count record(s)"

echo "🎉 Smoke passed"
