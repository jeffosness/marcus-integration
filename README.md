Marcus > Salesforce (MCP) — Integration README

This service lets Marcus query a customer’s Salesforce read-only data via a provider-neutral intent JSON. We compile intent ? SOQL, execute securely, and return Salesforce JSON.

TL;DR

Send user to connect their Salesforce.

Check their status.

Call one internal endpoint with an intent JSON (server-to-server using a shared secret).

0) What’s running

oauth (Apache/PHP, port 8081): public endpoints for auth; internal endpoints for intent > SOQL queries.

db, redis, worker, mcp: support services you already have running.

ARKON – Token & Tenant Conventions

Canonical Salesforce tenant key: use the 18-character Org ID (example: 00Dfn000006B849EAC).

Environment variable: set the tenant in .env and pass it into the oauth container via docker-compose.yml.

.env

TENANT_SF_ORG_ID=00Dfn000006B849EAC


docker-compose.yml (oauth service)

services:
  oauth:
    # ...
    environment:
      - TOKEN_SERVICE_SHARED_SECRET=${TOKEN_SERVICE_SHARED_SECRET}
      - TENANT_SF_ORG_ID=${TENANT_SF_ORG_ID}


Where tokens are stored: MySQL table oauth_tokens keyed by the 18-char Org ID.

Run PHP inside containers (we don’t install php-cli on the host). Default service: oauth.

Token check (host)

export ORG=$TENANT_SF_ORG_ID
export SECRET=$(grep -E '^TOKEN_SERVICE_SHARED_SECRET=' .env | cut -d= -f2)
curl -si "https://oauth.phoneburner.biz/internal/token.php?tenantId=${ORG}&secret=${SECRET}" | head -n 30


Provider test (container)

docker compose exec oauth php /app/debug/test_salesforce_read_provider_env.php

1) Base URL

Use the subdomain:

https://oauth.phoneburner.biz


(We do not use the apex/root phoneburner.biz.)

2) Auth flow (for an end user)

Use a stable, URL-safe userId you control (e.g., marcus-user-demo).

Begin OAuth (browser)

GET https://oauth.phoneburner.biz/auth_sf_begin.php?userId=<UNIQUE_USERNAME>


Check status (server or browser)

GET https://oauth.phoneburner.biz/auth_sf_status.php?provider=salesforce&userId=<UNIQUE_USERNAME>


On success this returns a tenantId. You can cache it; the system can also resolve it later from userId.
Your app must store: the userId you chose (your stable key).

3) Server-to-server queries (the one endpoint you call)

Endpoint

POST https://oauth.phoneburner.biz/internal/crm_search.php


Headers

Content-Type: application/json
X-Internal-Auth: <TOKEN_SERVICE_SHARED_SECRET>


Body (example)

{
  "provider": "salesforce",
  "userId": "marcus-user-demo",
  "intent": {
    "version": "1.0",
    "action": "search",
    "object": "contact",
    "select": ["id", "firstName", "lastName", "email"],
    "filters": [
      {"field": "email", "op": "eq", "value": "a@example.com"}
    ],
    "limit": 5
  }
}


Response (shape)

{
  "provider": "salesforce",
  "userId": "marcus-user-demo",
  "tenantId": "00DxxxxxxxxxxxxXXX",
  "action": "search",
  "object": "contact",
  "soql": "SELECT ...",
  "result": { "totalSize": 1, "done": true, "records": [ ... ] }
}


SOQL is included for transparency/debugging.

Secret lookup

docker compose exec oauth printenv TOKEN_SERVICE_SHARED_SECRET


Rotate by updating env and:

docker compose up -d oauth

4) Intent spec (summary)

Objects

contact, lead, account

Canonical select fields

contact: id, firstName, lastName, email, phone, accountName

lead: id, firstName, lastName, email, phone, accountName (Company)

account: id, accountName, phone

Canonical filters (examples)

name.contains ? matches FirstName/LastName (or Account.Name / Company)

email.eq / email.in

phone.contains

id.eq / id.in (guardrail: max 25 values)

Dynamic provider fields (native)

Use native.<FieldName> for any Salesforce field (incl. custom & relationships):

native.Website, native.Industry, native.NumberOfEmployees

native.CreatedDate

Relationships: native.Parent.Name

Custom: native.MyCustom__c

Supported ops for native.*

Text-ish: eq, contains, in

Numeric: eq, gt, gte, lt, lte, in, between

Date/Datetime: eq, gt, gte, lt, lte, between

Boolean: eq
Dates use YYYY-MM-DD (unquoted in SOQL).
Datetimes use ISO Z, e.g. 2024-01-01T00:00:00Z (unquoted).

Sorting (optional)

"sort": { "by": "<canonical>|native.<Field>", "dir": "asc|desc" }


Limits & guardrails

limit is capped per provider (Salesforce demo = 100 per page).

in lists limited to 25 values.

5) Copy-ready examples

A) Contact by email (exact)

curl -sS -H "Content-Type: application/json" \
     -H "X-Internal-Auth: $TOKEN_SERVICE_SHARED_SECRET" \
     --data-binary '{
       "provider":"salesforce","userId":"marcus-user-demo",
       "intent":{
         "version":"1.0","action":"search","object":"contact",
         "select":["id","firstName","lastName","email"],
         "filters":[{"field":"email","op":"eq","value":"a@example.com"}],
         "limit":1
       }
     }' \
     https://oauth.phoneburner.biz/internal/crm_search.php


B) Account by phone (contains)

"intent": {
  "version":"1.0","action":"search","object":"account",
  "select":["id","accountName","phone"],
  "filters":[{"field":"phone","op":"contains","value":"905"}],
  "limit":3
}


C) Native field (employees between) + sort

"intent": {
  "version":"1.0","action":"search","object":"account",
  "select":["id","accountName","native.NumberOfEmployees"],
  "filters":[{"field":"native.NumberOfEmployees","op":"between","values":[500,20000]}],
  "sort":{"by":"native.NumberOfEmployees","dir":"desc"},
  "limit":3
}


D) Date range using native.CreatedDate

"intent": {
  "version":"1.0","action":"search","object":"account",
  "select":["id","accountName","native.CreatedDate"],
  "filters":[{"field":"native.CreatedDate","op":"between","values":["2024-01-01","2026-01-01"]}],
  "sort":{"by":"native.CreatedDate","dir":"desc"},
  "limit":2
}


E) Read by Id

"intent": {
  "version":"1.0","action":"read","object":"account",
  "select":["id","accountName","phone"],
  "id": "001xxxxxxxxxxxxAAA"
}

6) Troubleshooting (fast)

401 unauthorized: bad/missing X-Internal-Auth header. Re-check the secret.

404 tenant_not_found_for_user: user hasn’t finished auth or wrong userId.

soql_parse_failed / compile_failed: intent validation failed (unknown fields/op). See the message.

Too many values for in (max 25): trim your list.

7) Where things live (for your team)

Intent compiler: /app/src/intent_compile.php

Canonical mappings in spec/providers/salesforce.json

Supports native.*, between, typed ops, sort, etc.

Orchestrator: /app/src/internal/crm_search.php

Resolves tenant, pulls describe, calls compiler, executes SOQL.

HTTP shim: /var/www/html/internal/crm_search.php

Validates header, forwards to orchestrator (server-side only).

Provider spec: /app/spec/providers/salesforce.json

---

## MCP HTTP Endpoints (Salesforce, read-only)

_All endpoints are served by the **oauth** container (Apache/PHP) on **port 8081** and require the header `X-Internal-Auth: <TOKEN_SERVICE_SHARED_SECRET>`._

### Prereq (host)
    cd /opt/marcus-integration
    export SECRET="$(grep -E '^TOKEN_SERVICE_SHARED_SECRET=' .env | cut -d= -f2)"

### Health (auth-required)
    curl -sS -H "X-Internal-Auth: $SECRET" \
      "http://localhost:8081/mcp/index.php/health"
    # => {"ok":true,"service":"mcp","time":"..."}

### Provider status
    curl -sS -H "X-Internal-Auth: $SECRET" \
      "http://localhost:8081/mcp/index.php/providers/salesforce/status?user=marcus-user-demo"

### Contact search (ContactLite[])
    curl -sS -H "X-Internal-Auth: $SECRET" \
      "http://localhost:8081/mcp/index.php/providers/salesforce/contacts/search?q=smith&limit=3&user=marcus-user-demo"

### Contact by id (ContactFull)
    CONTACT_ID="003fn000002t8OIAAY"
    curl -sS -H "X-Internal-Auth: $SECRET" \
      "http://localhost:8081/mcp/index.php/providers/salesforce/contacts/$CONTACT_ID?user=marcus-user-demo"

### Tenant resolve (userId ? tenantId)
    curl -sS -H "X-Internal-Auth: $SECRET" \
      "http://localhost:8081/mcp/index.php/tenant/resolve?provider=salesforce&user=marcus-user-demo"
    # => {"provider":"salesforce","userRef":"...","tenantId":"00Dfn000006B849EAC"}

## MCP Actions + Tools (Discovery & Execution)

**Base URL:** `https://oauth.phoneburner.biz`  
**Auth header (required on all routes):** `X-Internal-Auth: <TOKEN_SERVICE_SHARED_SECRET>`

### Bootstrap (connection + objects; optional field pre-warm)
GET /mcp/index.php/providers/salesforce/bootstrap?user={user}

optional: &describe=contact,lead (pre-warm selected object describes)
optional: &expand=describes (pre-warm contact+lead+account)

Returns:
- `isConnected` (bool), `objects` (e.g. `["contact","lead","account"]`)
- `authUrl` (when not connected), `recheckUrl`
- Convenience links: `actionsUrl`, `toolsUrl`
- Optional `describes` when using `&describe=` or `&expand=describes`

### Actions discovery (what Marcus can DO)
GET /mcp/index.php/actions/catalog
GET /mcp/index.php/actions/salesforce


Current actions:
- `bootstrap`
- `list_objects`
- `describe_fields`
- `query_records`
- `create_activity` (Call Task)

> “Tools” (legacy read schemas) are still available at:
> `GET /mcp/index.php/tools/catalog`, `GET /mcp/index.php/tools/salesforce`

### Describe fields for a chosen object
GET /mcp/index.php/providers/salesforce/objects/{object}/fields?user={user}

{object} ? contact | lead | account
pgsql
Copy code
Use this metadata to build filters from the user’s request.

### Query records to review (validated read)
POST /mcp/index.php/providers/salesforce/query
Headers: X-Internal-Auth, Content-Type: application/json
Body:
{
"user": "marcus-user-demo",
"object": "contact",
"select": ["Id","Name","Phone","Email"],
"where": [ { "field":"Phone", "op":"contains", "value":"303" } ],
"orderBy": { "field":"Name", "dir":"ASC" },
"limit": 25,
"offset": 0
}


Response includes `totalSize`, `records`, `hasMore`, `nextOffset`.

### Log a call (create Activity ? TaskSubtype=Call)
POST /mcp/index.php/providers/salesforce/activities
Headers: X-Internal-Auth, Content-Type: application/json
Body (required): user, who_id, status, activity_date

Example:
{
"user": "marcus-user-demo",
"who_id": "003fn000002t8OIAAY",
"status": "Completed",
"activity_date": "2025-09-26",
"call_type": "Outbound",
"call_disposition": "Connected",
"call_duration": 48,
"called_number": "+1 (555) 867-5309",
"description": "Dialed by Marcus"
}


Notes:
- Subject templating via env: set `MCP_SUBJECT_TEMPLATE` (default: `Marcus Call: {disposition}`).
- Server enforces `"TaskSubtype": "Call"`.
- If `called_number` is present, it's appended into the Description.
- `"user"` may be in the body (preferred) or as `?user=`.
- Subject templating via env: `MCP_SUBJECT_TEMPLATE` (default: `Marcus Call: {disposition}`).




**Notes**
- Use the **18-char** Org ID everywhere (e.g., `00Dfn000006B849EAC`).
- PHP runs **inside containers** only; don’t install `php-cli` on the host.
- Pretty URLs without `index.php` are deferred; use the paths above for now.

---

## Contact

Ping Jeff / Platform team for the base URL and shared secret. Demo user: `marcus-user-demo`.

---

## Quick Setup
```bash
cp .env.example .env && nano .env  # fill TOKEN_SERVICE_SHARED_SECRET + TENANT_SF_ORG_ID (18-char)
docker compose up -d oauth         # start/refresh the MCP endpoints
curl -s -H "X-Internal-Auth: $(grep TOKEN_SERVICE_SHARED_SECRET .env | cut -d= -f2)" https://oauth.phoneburner.biz/mcp/index.php/health


---

## Contributing
- Use feature branches and open a Pull Request into `main`.
- One approval is required (branch protection).


## How to run quick checks

- **Secrets match** (shared secret across containers):

  make secrets

make smoke
BASE_URL=https://mcp.phoneburner.biz SECRET=... make smoke

## 3) Optional: pre-push safety net (runs smoke before `git push`)
If you want a local guardrail:

mkdir -p .git/hooks
cat > .git/hooks/pre-push <<'EOF'
#!/usr/bin/env bash
set -euo pipefail
echo "Running MCP smoke before push..."
if ! ./scripts/mcp_smoke_read.sh >/dev/null; then
  echo "âŒ Smoke failed. Fix before pushing (override with: SKIP_SMOKE=1 git push)." >&2
  exit 1
fi
echo "âœ… Smoke passed"
