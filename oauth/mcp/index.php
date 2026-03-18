<?php
declare(strict_types=1);/**
 * MCP endpoints (read + a small write allowlist) served by the oauth container.
 * Supports BOTH:
 *   /mcp/providers/...
 *   /mcp/index.php/providers/...
 */require_once '/app/src/mcp/http_util.php';
require_once '/app/src/mcp/provider_factory_read.php';
require_once '/app/src/lib/crm/CRMService.php';// Optional per-request debug knob (works with ?debug=1 or header X-Debug: 1)
$__mcp_debug = (($_GET['debug'] ?? '') === '1') || (($_SERVER['HTTP_X_DEBUG'] ?? '') === '1');/**
 * Resolve the Salesforce tenant/org for a given userRef by calling auth status.
 * Uses AUTH_BASE_URL env so it works locally and in prod.
 */
function mcp_resolve_tenant_for_user(string $userRef): ?string {
  $candidates = [];
  if ($env = getenv('AUTH_BASE_URL'))   { if (trim($env) !== '') $candidates[] = rtrim($env, '/'); }
  if ($pub = getenv('PUBLIC_BASE_URL')) { if (trim($pub) !== '') $candidates[] = rtrim($pub, '/'); }
  // Public domain first (prod)
  $candidates[] = 'https://oauth.phoneburner.biz';
  // Container / localhost fallbacks
  $candidates[] = 'http://oauth';
  $candidates[] = 'http://localhost';
  $candidates[] = 'http://localhost:8080';
  $candidates[] = 'http://localhost:8081';
  // IMPORTANT: send the internal header so the status endpoint authorizes us
  $secret = getenv('TOKEN_SERVICE_SHARED_SECRET') ?: '';
  foreach ($candidates as $base) {
    $statusUrl = rtrim($base, '/') . '/internal/auth_sf_status.php?provider=salesforce&userId=' . rawurlencode($userRef);
    $ch = curl_init($statusUrl);
    $headers = [];
    if ($secret !== '') $headers[] = 'X-Internal-Auth: ' . $secret;
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT        => 5,
      CURLOPT_HTTPHEADER     => $headers,
      CURLOPT_FOLLOWLOCATION => true,
    ]);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($resp !== false && $code === 200) {
      $j = json_decode($resp, true);
      if (is_array($j) && !empty($j['tenantId'])) {
        return (string) $j['tenantId'];
      }
    }
  }
  return null;
}
// --- request parsing and basic logging ---
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$__t0   = microtime(true);register_shutdown_function(function() use ($__t0) {
  $ms = (int) round((microtime(true) - $__t0) * 1000);
  mcp_log('req_done', ['status' => http_response_code(), 'ms' => $ms]);
});// must begin with /mcp
$prefix = '/mcp';
if (strpos($path, $prefix) !== 0) err(404, 'not_found');// subpath after /mcp (strip optional /index.php prefix)
$sub = substr($path, strlen($prefix));
$providerInPath = null;
if (preg_match('#^/providers/([^/]+)#', $sub, $m)) {
  $providerInPath = strtolower($m[1]);
}
if (strpos($sub, '/index.php') === 0) {
  $sub = substr($sub, strlen('/index.php'));
  if ($sub === '') $sub = '/';
}// internal auth header required
header('X-MCP-Version: ' . (getenv('MCP_VERSION') ?: '1.0'));
require_internal_secret();
header('X-Request-Id: ' . mcp_request_id());
mcp_log('req_start', ['sub' => $sub]);// --- Write allowlist (keep guards; only enable explicit write endpoints) ---
$writeAllowlist = [
  'POST' => [
    '#^/providers/salesforce/activities$#',  // create Call/Task
    '#^/providers/salesforce/query$#',
    '#^/providers/hubspot/objects/[a-z_]+/query$#i',
  ],
];// If not GET, enforce allowlist
if ($method !== 'GET') {
  $ok = false;
  foreach ($writeAllowlist[$method] ?? [] as $rx) {
    if (preg_match($rx, $sub)) { $ok = true; break; }
  }
  if (!$ok) err(405, 'method_not_allowed');
}// --- Read-only GET routes (405 if POST/PUT/etc) ---
$readOnlyGetRoutes = [
  '#^/providers/salesforce/status$#',
  '#^/providers/salesforce/contacts/search$#',
  '#^/providers/salesforce/contacts/[A-Za-z0-9]{15,18}$#',
  '#^/providers/salesforce/objects$#',
  '#^/providers/salesforce/objects/[a-z_]+/fields$#i',
  '#^/providers/salesforce/objects/[a-z_]+/fields/search$#i',
  '#^/providers/salesforce/bootstrap$#',
  '#^/providers/hubspot/objects$#',
  '#^/providers/hubspot/objects/[a-z_]+/fields$#i',
  '#^/providers/hubspot/contacts/search$#',
  '#^/providers/hubspot/contacts/[0-9]+$#',
  '#^/tenant/resolve$#',
  '#^/health$#',
  '#^/actions/catalog$#',
  '#^/actions/salesforce$#',
  '#^/tools/catalog$#',
  '#^/tools/salesforce$#',
];$matchesReadOnlyGet = false;
foreach ($readOnlyGetRoutes as $re) {
  if (preg_match($re, $sub)) { $matchesReadOnlyGet = true; break; }
}
if ($matchesReadOnlyGet && $method !== 'GET') {
  mcp_log('method_not_allowed', ['route' => $sub, 'method' => $method]);
  header('Allow: GET');
  err(405, 'method_not_allowed');
}// inputs
$userRef = $_GET['user'] ?? 'marcus-user-demo';// write vs read knobs
$isQueryRead = ($method === 'POST' && $sub === '/providers/salesforce/query');
$isWrite     = (!$isQueryRead) && (
                 ($method !== 'GET') ||
                 preg_match('#^/providers/[^/]+/(contacts|leads|accounts)/(create|update|upsert|delete)\b#', $sub)
               );// rate-limit knobs
$RL_USER_BURST  = (int) (getenv($isWrite ? 'MCP_RL_USER_BURST_WRITE'  : 'MCP_RL_USER_BURST_READ')  ?: ($isWrite ? 6   : 30));
$RL_USER_WIN    = (int) (getenv($isWrite ? 'MCP_RL_USER_WIN_WRITE'    : 'MCP_RL_USER_WIN_READ')    ?: 10);
$RL_ORG_BURST   = (int) (getenv($isWrite ? 'MCP_RL_ORG_BURST_WRITE'   : 'MCP_RL_ORG_BURST_READ')   ?: ($isWrite ? 30  : 150));
$RL_ORG_WIN     = (int) (getenv($isWrite ? 'MCP_RL_ORG_WIN_WRITE'     : 'MCP_RL_ORG_WIN_READ')     ?: 10);
$RL_ORG_AVG     = (int) (getenv($isWrite ? 'MCP_RL_ORG_AVG_WRITE'     : 'MCP_RL_ORG_AVG_READ')     ?: ($isWrite ? 120 : 600));
$RL_ORG_AVG_WIN = (int) (getenv($isWrite ? 'MCP_RL_ORG_AVG_WIN_WRITE' : 'MCP_RL_ORG_AVG_WIN_READ') ?: 300);

if ($sub !== '/health') {
  if ($providerInPath === 'salesforce' || $providerInPath === null) {
    // Salesforce paths (default)
    $org = getenv('TENANT_SF_ORG_ID') ?: null;
    if (!$org) {
      $tmp = mcp_resolve_tenant_for_user($userRef);
      if ($tmp) { $org = $tmp; putenv('TENANT_SF_ORG_ID='.$org); }
    }
    mcp_rate_limit("sf:$userRef:$sub", $RL_USER_BURST, $RL_USER_WIN);
    if ($org) {
      mcp_rate_limit("sf:org:$org:$sub", $RL_ORG_BURST, $RL_ORG_WIN);
      mcp_rate_limit("sf:org:$org:avg",  $RL_ORG_AVG,   $RL_ORG_AVG_WIN);
    }
  } elseif ($providerInPath === 'hubspot') {
    // HubSpot paths — keep it simple for now (user-level RL only)
    mcp_rate_limit("hs:$userRef:$sub", $RL_USER_BURST, $RL_USER_WIN);
    // (We’ll add HS org-level RL later when we introduce HS tenant resolution here.)
  }
}
try {
  if ($method === 'POST' && $sub === '/providers/salesforce/query') {
    $prov = ProviderFactoryRead::salesforce($userRef);
    $raw  = file_get_contents('php://input');
    $body = json_decode($raw, true);
    if (!is_array($body)) { err(400, 'invalid_json'); }    $u       = (string)($body['user']    ?? $userRef);
    $object  = (string)($body['object']  ?? '');
    $select  = is_array($body['select']  ?? null) ? $body['select']  : null;
    $where   = is_array($body['where']   ?? null) ? $body['where']   : [];
    $orderBy = is_array($body['orderBy'] ?? null) ? $body['orderBy'] : null;
    $limit   = isset($body['limit'])  ? max(1, min(100, (int)$body['limit'])) : 25;
    $offset  = isset($body['offset']) ? max(0, (int)$body['offset']) : 0;    try {
            $result     = $prov->queryObjectRecords($u, $object, $select, $where, $orderBy, $limit, $offset);
      $rows       = $result['records']    ?? [];
      $totalSize  = (int)($result['totalSize'] ?? 0);
      $hasMore    = ($offset + $limit) < $totalSize;
      $nextOffset = $hasMore ? ($offset + $limit) : null;      mcp_log('query_ok', ['provider'=>'salesforce','object'=>$object,'limit'=>$limit,'offset'=>$offset,'count'=>count($rows),'total'=>$totalSize]);      // Build response
      $out = [
        'provider'   => 'salesforce',
        'userRef'    => $u,
        'object'     => $object,
        'totalSize'  => $totalSize,
        'limit'      => $limit,
        'offset'     => $offset,
        'hasMore'    => $hasMore,
        'nextOffset' => $nextOffset,
        'records'    => $rows
      ];      // If provider included _debug and caller asked for it, surface it
      if ($__mcp_debug && isset($result['_debug'])) {
        $out['_debug'] = $result['_debug'];
      }      json_out(200, $out);
      return;    } catch (InvalidArgumentException $e) {
      err(400, 'bad_query', ['detail'=>$e->getMessage()]);
    } catch (Throwable $e) {
      mcp_log('error', ['type'=>'query_error','detail'=>mb_substr($e->getMessage(),0,300)]);
      err(500, 'server_error');
    }
  }  // GET /tools/catalog
  if ($method === 'GET' && $sub === '/tools/catalog') {
    $file = '/app/src/mcp/tools/salesforce.tools.json';
    if (!is_file($file)) err(500, 'tools_missing', ['path'=>$file]);
    $raw = file_get_contents($file);
    $j   = json_decode($raw, true);
    if (!is_array($j)) err(500, 'tools_invalid_json');
    json_out(200, ['manifests' => [$j]]);
    return;
  }  // GET /tools/salesforce
  if ($method === 'GET' && $sub === '/tools/salesforce') {
    $file = '/app/src/mcp/tools/salesforce.tools.json';
    if (!is_file($file)) err(500, 'tools_missing', ['path'=>$file]);
    header('Content-Type: application/json');
    readfile($file);
    exit;
  }  // GET /actions/catalog
  if ($method === 'GET' && $sub === '/actions/catalog') {
    $file = '/app/src/mcp/actions/salesforce.actions.json';
    if (!is_file($file)) err(500, 'actions_missing', ['path'=>$file]);
    $raw = file_get_contents($file);
    $j   = json_decode($raw, true);
    if (!is_array($j)) err(500, 'actions_invalid_json');
    json_out(200, ['manifests' => [$j]]);
    return;
  }  // GET /actions/salesforce
  if ($method === 'GET' && $sub === '/actions/salesforce') {
    $file = '/app/src/mcp/actions/salesforce.actions.json';
    if (!is_file($file)) err(500, 'actions_missing', ['path'=>$file]);
    header('Content-Type: application/json');
    readfile($file);
    exit;
  }  // GET /providers/salesforce/status
  if ($method === 'GET' && $sub === '/providers/salesforce/status') {
    $prov = ProviderFactoryRead::salesforce($userRef);
    $res = $prov->getAuthStatus($userRef);
    $connected = is_array($res) ? ($res['isConnected'] ?? null)
                                : (property_exists($res, 'isConnected') ? $res->isConnected : null);
    $ms = (int) round((microtime(true) - $__t0) * 1000);
    mcp_log('status_ok', ['provider'=>'salesforce','isConnected'=>$connected,'ms'=>$ms]);
    json_out(200, $res);
  }  // GET /providers/salesforce/contacts/search
  if ($method === 'GET' && $sub === '/providers/salesforce/contacts/search') {
    $prov = ProviderFactoryRead::salesforce($userRef);
    $q      = $_GET['q']     ?? null;
    $email  = $_GET['email'] ?? null;
    $phone  = $_GET['phone'] ?? null;
    $limit  = isset($_GET['limit'])  ? max(1, (int)$_GET['limit'])  : 25;
    $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0;    mcp_log('search_start', ['provider'=>'salesforce','q'=>$q,'email'=>$email,'phone'=>$phone,'limit'=>$limit,'offset'=>$offset]);    $res = $prov->searchContacts($userRef, new SearchQuery(
      q:     $q     ?: null,
      email: $email ?: null,
      phone: $phone ?: null,
      limit: $limit,
      offset:$offset
    ));    $ms = (int) round((microtime(true) - $__t0) * 1000);
    mcp_log('search_ok', ['provider'=>'salesforce','count'=>is_array($res)?count($res):null,'ms'=>$ms]);
    json_out(200, $res);
  }  // POST /providers/salesforce/activities (WRITE)
  if ($method === 'POST' && $sub === '/providers/salesforce/activities') {
    $raw = file_get_contents('php://input');
    $in  = json_decode($raw, true);
    if (!is_array($in)) {
      http_response_code(400);
      echo json_encode(['error'=>'invalid_json','raw'=>$raw]);
      exit;
    }
    if (isset($in['user']) && is_string($in['user']) && $in['user'] !== '') {
      $userRef = $in['user'];
    }    // Canonicalized fields (accepts friendly aliases)
    $subject   = isset($in['subject']) ? trim((string)$in['subject']) : '';
    $status    = trim((string)($in['status'] ?? 'Completed'));
    $activity  = trim((string)($in['activity_date'] ?? gmdate('Y-m-d')));
    $whoId     = trim((string)($in['who_id'] ?? ($in['contact_id'] ?? '')));
    $whatId    = trim((string)($in['what_id'] ?? ''));
    $callType  = isset($in['call_type']) ? trim((string)$in['call_type']) : null;    // NEW: accept both "call_disposition" and "disposition"
    $disp = isset($in['call_disposition']) ? trim((string)$in['call_disposition'])
         : (isset($in['disposition'])      ? trim((string)$in['disposition'])      : null);    // NEW: accept both "call_duration" and "duration_seconds"
    $dur  = isset($in['duration_seconds']) ? (int)$in['duration_seconds']
         : (isset($in['call_duration'])    ? (int)$in['call_duration']    : null);    $desc      = isset($in['description'])   ? (string)$in['description']   : '';
    $calledNum = isset($in['called_number']) ? trim((string)$in['called_number']) : null;    // Subject templating via env (fallback default)
    $template = getenv('MCP_SUBJECT_TEMPLATE');
    if (!$template) {
      foreach (['/app/.env', '/var/www/html/.env'] as $envFile) {
        if (is_readable($envFile)) {
          foreach (file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            if (strpos($line, 'MCP_SUBJECT_TEMPLATE=') === 0) {
              $template = substr($line, strlen('MCP_SUBJECT_TEMPLATE='));
              break 2;
            }
          }
        }
      }
    }
    if (!$template) $template = 'Marcus Call: {disposition}';    if ($subject === '') {
      $dispVal  = ($disp !== null && $disp !== '') ? $disp : 'Unknown';
      $replFrom = ['{disposition}', '{type}', '{duration}', '{number}', '{date}'];
      $replTo   = [$dispVal, $callType ?: '', ($dur !== null ? (string)$dur : ''), $calledNum ?: '', $activity];
      $subject  = str_replace($replFrom, $replTo, $template);
      $subject  = trim(preg_replace('/\s+/', ' ', $subject));
    }
    if ($subject === '' || strtolower($subject) === 'marcus call') {
      $subject = 'Marcus Call: ' . (($disp !== null && $disp !== '') ? $disp : 'Unknown');
    }    if ($whoId === '' && $whatId === '') {
      http_response_code(400);
      echo json_encode(['error'=>'missing_target','hint'=>'Provide who_id (Lead/Contact) or what_id (Account/Opportunity/etc).']);
      exit;
    }
    if ($calledNum !== null && $calledNum !== '') {
      $desc = rtrim($desc . "\nCalled Number: " . $calledNum);
    }    // Token via tenant resolution
    require_once '/app/src/lib/token_client.php';
    $tenantId = mcp_resolve_tenant_for_user($userRef);
    if (!$tenantId) {
      err(401, 'user_not_connected', ['userRef' => $userRef]);
    }
    $t = get_fresh_token($tenantId);
    if (!isset($t['instance_url'], $t['access_token'])) {
      http_response_code(502);
      echo json_encode(['error'=>'token_error','detail'=>$t], JSON_UNESCAPED_SLASHES);
      exit;
    }    $instance = rtrim($t['instance_url'], '/');
    $access   = $t['access_token'];    $payload = [
      'Subject'      => $subject,
      'Status'       => $status,
      'ActivityDate' => $activity,
      'Description'  => $desc,
      'TaskSubtype'  => 'Call',
    ];
    if ($whoId !== '')                     $payload['WhoId']                   = $whoId;
    if ($whatId !== '')                    $payload['WhatId']                  = $whatId;
    if ($callType !== null && $callType !== '') $payload['CallType']          = $callType;
    if ($disp     !== null && $disp     !== '') $payload['CallDisposition']   = $disp;
    if ($dur      !== null && $dur      > 0)     $payload['CallDurationInSeconds'] = $dur;    $url = $instance . '/services/data/v61.0/sobjects/Task/';
    $h   = [
      'Authorization: Bearer ' . $access,
      'Accept: application/json',
      'Content-Type: application/json',
    ];    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);    if ($err) {
      http_response_code(502);
      echo json_encode(['error'=>'curl_error','detail'=>$err], JSON_UNESCAPED_SLASHES);
      exit;
    }    if ($code === 201) {
      http_response_code(201);
      echo $body; // {"id":"...","success":true,"errors":[]}
      exit;
    }    http_response_code($code ?: 502);
    echo ($body !== false && $body !== null && $body !== '') ? $body : json_encode(['error'=>'empty_response']);
    exit;
  }  // GET /providers/salesforce/contacts/{id}
  if ($method === 'GET' && preg_match('#^/providers/salesforce/contacts/([A-Za-z0-9]{15,18})$#', $sub, $m)) {
    $prov = ProviderFactoryRead::salesforce($userRef);
    $id  = $m[1];
    mcp_log('get_contact_start', ['provider'=>'salesforce','id'=>$id]);
    $res = $prov->getContactById($userRef, $id);
    $name = is_array($res) ? ($res['displayName'] ?? null)
                           : (property_exists($res, 'displayName') ? $res->displayName : null);
    $ms = (int) round((microtime(true) - $__t0) * 1000);
    mcp_log('get_contact_ok', ['provider'=>'salesforce','id'=>$id,'displayName'=>$name,'ms'=>$ms]);
    json_out(200, $res);
  }  // GET /providers/salesforce/objects
  if ($method === 'GET' && $sub === '/providers/salesforce/objects') {
    $prov = ProviderFactoryRead::salesforce($userRef);
    $res = $prov->listObjects($userRef);
    mcp_log('schema_objects_ok', ['provider'=>'salesforce','count'=>count($res['objects'] ?? [])]);
    json_out(200, ['provider'=>'salesforce','userRef'=>$userRef,'objects'=>$res['objects'] ?? []]);
  }  // GET /providers/salesforce/objects/{object}/fields
  if ($method === 'GET' && preg_match('#^/providers/salesforce/objects/([a-z]+(?:_[a-z]+)*)/fields$#i', $sub, $m)) {
    $prov = ProviderFactoryRead::salesforce($userRef);
    $object = strtolower($m[1]);
    try {
      $desc = $prov->describeObjectFields($userRef, $object);
      mcp_log('schema_fields_ok', ['provider'=>'salesforce','object'=>$object,'count'=>count($desc['fields'] ?? [])]);
      json_out(200, $desc);
    } catch (InvalidArgumentException $e) {
      err(400, 'unknown_object', ['object'=>$object]);
    }
  }  // GET /providers/salesforce/objects/{object}/fields/search?q=...
  if ($method === 'GET' && preg_match('#^/providers/salesforce/objects/([a-z]+(?:_[a-z]+)*)/fields/search$#i', $sub, $m)) {
    $prov = ProviderFactoryRead::salesforce($userRef);
    $object = strtolower($m[1]);
    $q = trim((string)($_GET['q'] ?? ''));
    try {
      $matches = $prov->searchObjectFields($userRef, $object, $q);
      mcp_log('schema_field_search_ok', ['provider'=>'salesforce','object'=>$object,'q'=>$q,'count'=>count($matches['matches'] ?? [])]);
      json_out(200, $matches);
    } catch (InvalidArgumentException $e) {
      err(400, 'unknown_object', ['object'=>$object]);
    }
  }  // GET /providers/salesforce/bootstrap?user=<userRef>
  if ($method === 'GET' && $sub === '/providers/salesforce/bootstrap') {
    $u = $_GET['user'] ?? 'marcus-user-demo';    $tenantId = mcp_resolve_tenant_for_user($u);
    if (!$tenantId) {
      $authUrl = 'https://oauth.phoneburner.biz/auth_sf_begin.php?userId=' . rawurlencode($u);
      mcp_log('bootstrap_auth_required', ['provider'=>'salesforce','userRef'=>$u]);
      json_out(200, [
        'provider'    => 'salesforce',
        'userRef'     => $u,
        'isConnected' => false,
        'authUrl'     => $authUrl,
        'recheckUrl'  => '/mcp/index.php/providers/salesforce/bootstrap?user=' . rawurlencode($u),
        'actionsUrl'  => '/mcp/index.php/actions/salesforce',
        'toolsUrl'    => '/mcp/index.php/tools/salesforce',
        'message'     => 'User not connected. Redirect user to authUrl to sign in.'
      ]);
      return;
    }    require_once '/app/src/lib/crm/SalesforceReadProvider.php';
    $probe  = new SalesforceReadProvider($tenantId);
    $status = $probe->getAuthStatus($u);    if (!$status->isConnected) {
      $authUrl = 'https://oauth.phoneburner.biz/auth_sf_begin.php?userId=' . rawurlencode($u);
      mcp_log('bootstrap_token_invalid', ['provider'=>'salesforce','userRef'=>$u,'tenantId'=>$tenantId]);
      json_out(200, [
        'provider'    => 'salesforce',
        'userRef'     => $u,
        'isConnected' => false,
        'authUrl'     => $authUrl,
        'recheckUrl'  => '/mcp/index.php/providers/salesforce/bootstrap?user=' . rawurlencode($u),
        'message'     => 'Access expired or invalid. Redirect user to authUrl to re-connect.'
      ]);
      return;
    }    $objects   = $probe->listObjects($u)['objects'] ?? [];
    $expand    = $_GET['expand']   ?? '';
    $describe  = $_GET['describe'] ?? '';
    $toDescribe = [];    if ($expand === 'describes') {
      $toDescribe = ['contact','lead','account'];
    } elseif ($describe !== '') {
      foreach (explode(',', $describe) as $o) {
        $o = strtolower(trim($o));
        if (in_array($o, ['contact','lead','account'], true)) $toDescribe[] = $o;
      }
    }
    $describes = null;
    if ($toDescribe) {
      $describes = [];
      foreach ($toDescribe as $obj) {
        $describes[$obj] = $probe->describeObjectFields($u, $obj);
      }
    }    mcp_log('bootstrap_ok', ['provider'=>'salesforce','userRef'=>$u,'tenantId'=>$tenantId,'objects'=>count($objects)]);    $out = [
      'provider'    => 'salesforce',
      'userRef'     => $u,
      'isConnected' => true,
      'tenantId'    => $tenantId,
      'objects'     => $objects,
      'actionsUrl'  => '/mcp/index.php/actions/salesforce',
      'toolsUrl'    => '/mcp/index.php/tools/salesforce'
    ];
    if ($describes !== null) $out['describes'] = $describes;
    json_out(200, $out);
    return;
  }  


// ---- HubSpot: objects list (Step 1) ----
if ($method === 'GET' && $sub === '/providers/hubspot/objects') {
  $userRef = $_GET['user'] ?? '';
  if ($userRef === '') err(400, 'missing_user');

  $prov    = ProviderFactoryRead::hubspot($userRef);
  $objects = $prov->listObjects($userRef);

  json_out(200, ['ok' => true, 'objects' => $objects, 'provider' => 'hubspot']);
  return;
}


// ---- HubSpot: list objects ----
// GET /providers/hubspot/objects?user=HubDemo1


  // POST /providers/hubspot/objects/{object}/query (READ via POST)
  if ($method === 'POST' && preg_match('#^/providers/hubspot/objects/([a-z_]+)/query$#i', $sub, $m)) {
    $prov  = ProviderFactoryRead::hubspot($userRef);
    $raw   = file_get_contents('php://input') ?: '';
    $body  = json_decode($raw, true);
    if (!is_array($body)) { err(400, 'invalid_json'); }

    $u      = (string)($body['user']    ?? $userRef);
    $object = strtolower($m[1]);
    $select = $body['select'] ?? ['*'];
    $where  = $body['where']  ?? [];
    $limit  = (int)($body['limit']  ?? 20);
    $offset = (int)($body['offset'] ?? 0);

    $resp = $prov->query(object:$object, select:$select, where:$where, limit:$limit, offset:$offset);
    json_out(200, $resp);
  }



if ($method === 'GET' && $sub === '/providers/hubspot/objects') {
  $u = $_GET['user'] ?? '';
  if ($u === '') err(400, 'missing_user');

  $prov = ProviderFactoryRead::hubspot($u);
  $res = $prov->listObjects($u);
  mcp_log('list_objects_ok', ['provider'=>'hubspot','userRef'=>$u,'objects'=>$res]);
  json_out(200, ['provider'=>'hubspot','objects'=>$res]);
  return;
}

// ---- HubSpot: describe fields for an object ----
// GET /providers/hubspot/objects/{object}/fields?user=HubDemo1
if ($method === 'GET' && preg_match('#^/providers/hubspot/objects/([a-z]+(?:_[a-z]+)*)/fields$#i', $sub, $m)) {
  $u = $_GET['user'] ?? '';
  if ($u === '') err(400, 'missing_user');
  $object = strtolower($m[1]);

  $prov = ProviderFactoryRead::hubspot($u);
  try {
    $desc = $prov->describeObjectFields($u, $object);
    mcp_log('schema_describe_ok', ['provider'=>'hubspot','object'=>$object]);
    json_out(200, $desc);
  } catch (InvalidArgumentException $e) {
    err(400, 'unknown_object', ['object'=>$object]);
  }
  return;
}

// ---- HubSpot: search fields ----
// GET /providers/hubspot/objects/{object}/fields/search?q=...&user=HubDemo1
if ($method === 'GET' && preg_match('#^/providers/hubspot/objects/([a-z]+(?:_[a-z]+)*)/fields/search$#i', $sub, $m)) {
  $u = $_GET['user'] ?? '';
  if ($u === '') err(400, 'missing_user');
  $object = strtolower($m[1]);
  $q = trim((string)($_GET['q'] ?? ''));

  $prov = ProviderFactoryRead::hubspot($u);
  try {
    $matches = $prov->searchObjectFields($u, $object, $q);
    mcp_log('schema_field_search_ok', ['provider'=>'hubspot','object'=>$object,'q'=>$q,'count'=>count($matches['fields'] ?? [])]);
    json_out(200, $matches);
  } catch (InvalidArgumentException $e) {
    err(400, 'unknown_object', ['object'=>$object]);
  }
  return;
}

// ---- HubSpot: query records ----
// POST /providers/hubspot/objects/{object}/query?user=HubDemo1
// body: {"select":[...], "where":[{"field":"email","op":"eq","value":"x@y.com"}], "orderBy":[{"field":"createdate","dir":"desc"}], "limit":25, "offset":0}
if ($method === 'POST' && preg_match('#^/providers/hubspot/objects/([a-z]+(?:_[a-z]+)*)/query$#i', $sub, $m)) {
  $u = $_GET['user'] ?? '';
  if ($u === '') err(400, 'missing_user');
  $object = strtolower($m[1]);

  $prov = ProviderFactoryRead::hubspot($u);
  $payload = json_decode($raw, true) ?: [];
  $select  = $payload['select']  ?? null;
  $where   = $payload['where']   ?? [];
  $orderBy = $payload['orderBy'] ?? null;
  $limit   = (int)($payload['limit']  ?? 25);
  $offset  = (int)($payload['offset'] ?? 0);

  try {
    $res = $prov->queryObjectRecords($u, $object, $select, $where, $orderBy, $limit, $offset);
    mcp_log('query_ok', ['provider'=>'hubspot','object'=>$object,'count'=>$res['count'] ?? null]);
    json_out(200, $res);
  } catch (InvalidArgumentException $e) {
    err(400, 'unknown_object', ['object'=>$object]);
  }
  return;
}

// ---- HubSpot: bootstrap (status + objects + optional describes) ----
// GET /providers/hubspot/bootstrap?user=HubDemo1[&expand=describes][&describe=contact,company]
if ($method === 'GET' && $sub === '/providers/hubspot/bootstrap') {
  $u = $_GET['user'] ?? '';
  if ($u === '') err(400, 'missing_user');

  // Resolve token/tenant using same factory logic
  $probe = ProviderFactoryRead::hubspot($u);

  // If token/tenant invalid, return a reconnect suggestion (mirrors Salesforce flow)
  // internals: resolveTenantFromUserHS() already returns auth info used by factory; we can just try a cheap call:
  try {
    $auth = $probe->getAuthStatus($u);
    if (!$auth->connected) {
      $authUrl = '/oauth/index.php/hubspot/auth/start?user=' . rawurlencode($u);
      mcp_log('bootstrap_token_invalid', ['provider'=>'hubspot','userRef'=>$u,'tenantId'=>$auth->tenantId ?? null]);
      json_out(200, [
        'provider'    => 'hubspot',
        'userRef'     => $u,
        'isConnected' => false,
        'authUrl'     => $authUrl,
        'recheckUrl'  => '/mcp/index.php/providers/hubspot/bootstrap?user=' . rawurlencode($u),
        'message'     => 'Access expired or invalid. Redirect user to authUrl to re-connect.'
      ]);
      return;
    }
  } catch (\Throwable $e) {
    // Treat failures as disconnected
    $authUrl = '/oauth/index.php/hubspot/auth/start?user=' . rawurlencode($u);
    mcp_log('bootstrap_token_invalid', ['provider'=>'hubspot','userRef'=>$u]);
    json_out(200, [
      'provider'    => 'hubspot',
      'userRef'     => $u,
      'isConnected' => false,
      'authUrl'     => $authUrl,
      'recheckUrl'  => '/mcp/index.php/providers/hubspot/bootstrap?user=' . rawurlencode($u),
      'message'     => 'Access expired or invalid. Redirect user to authUrl to re-connect.'
    ]);
    return;
  }

  $objects   = $probe->listObjects($u);
  $expand    = $_GET['expand']   ?? '';
  $describe  = $_GET['describe'] ?? '';
  $toDescribe = [];

  if ($expand === 'describes') {
    // For HS MVP we have contact; you can add 'company','deal','call' as you implement them
    $toDescribe = ['contact'];
  } elseif ($describe !== '') {
    foreach (explode(',', $describe) as $o) {
      $o = strtolower(trim($o));
      if (in_array($o, ['contact','company','deal','call'], true)) $toDescribe[] = $o;
    }
  }

  $describes = null;
  if ($toDescribe) {
    $describes = [];
    foreach ($toDescribe as $obj) {
      try {
        $describes[$obj] = $probe->describeObjectFields($u, $obj);
      } catch (\Throwable $e) {
        // Best-effort; skip if not supported
      }
    }
  }

  mcp_log('bootstrap_ok', ['provider'=>'hubspot','userRef'=>$u,'objects'=>count($objects ?? [])]);

  $out = [
    'provider'    => 'hubspot',
    'userRef'     => $u,
    'isConnected' => true,
    'objects'     => $objects,
  ];
  if ($describes !== null) $out['describes'] = $describes;

  json_out(200, $out);
  return;
}






// ---- HubSpot: fields describe (contact only in Step 2) ----
if ($method === 'GET' && preg_match('#^/providers/hubspot/objects/([a-z_]+)/fields$#i', $sub, $m)) {
  $obj = strtolower($m[1]);
  $u   = $_GET['user'] ?? '';
  if ($u === '') err(400, 'missing_user');

  $prov = ProviderFactoryRead::hubspot($u);

  try {
    $desc = $prov->describeObjectFields($u, $obj);
    mcp_log('schema_fields_ok', ['provider'=>'hubspot','object'=>$obj,'count'=>count($desc['fields'] ?? [])]);
    json_out(200, $desc);
  } catch (InvalidArgumentException $e) {
    err(400, 'unknown_object', ['object'=>$obj]);
  } catch (Throwable $e) {
    mcp_log('error', ['type'=>'hs_fields_error','detail'=>mb_substr($e->getMessage(),0,300)]);
    err(500, 'server_error');
  }
}


// ---- HubSpot: contacts/search ----
if ($method === 'GET' && $sub === '/providers/hubspot/contacts/search') {
  $u = $_GET['user'] ?? '';
  if ($u === '') err(400, 'missing_user');

  $prov = ProviderFactoryRead::hubspot($u);

  $q      = $_GET['q']     ?? null;
  $email  = $_GET['email'] ?? null;
  $phone  = $_GET['phone'] ?? null;
  $limit  = isset($_GET['limit'])  ? max(1, (int)$_GET['limit'])  : 25;
  $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset']) : 0; // (ignored by HS for now)

  mcp_log('search_start', ['provider'=>'hubspot','q'=>$q,'email'=>$email,'phone'=>$phone,'limit'=>$limit,'offset'=>$offset]);

  $res = $prov->searchContacts($u, new SearchQuery(
    q:     $q     ?: null,
    email: $email ?: null,
    phone: $phone ?: null,
    limit: $limit,
    offset:$offset
  ));

  mcp_log('search_ok', ['provider'=>'hubspot','count'=>is_array($res)?count($res):null]);
  json_out(200, $res);
  return;
}

// ---- HubSpot: contacts/{id} ----
if ($method === 'GET' && preg_match('#^/providers/hubspot/contacts/([0-9]+)$#', $sub, $m)) {
  $u = $_GET['user'] ?? '';
  if ($u === '') err(400, 'missing_user');

  $prov = ProviderFactoryRead::hubspot($u);
  $id = $m[1];

  mcp_log('get_contact_start', ['provider'=>'hubspot','id'=>$id]);
  $res = $prov->getContactById($u, $id);
  json_out(200, $res);
  return;
}



  // GET /tenant/resolve?provider=salesforce&user=<userRef>
  if ($method === 'GET' && $sub === '/tenant/resolve') {
    $provName = $_GET['provider'] ?? 'salesforce';
    if ($provName !== 'salesforce') err(400, 'unknown_provider');    $u = $_GET['user'] ?? 'marcus-user-demo';    $base = getenv('AUTH_BASE_URL') ?: 'http://localhost:8081';
    $statusUrl = rtrim($base, '/') . '/internal/auth_sf_status.php?provider=salesforce&userId=' . rawurlencode($u);    $ch = curl_init($statusUrl);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>5]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);    if ($resp !== false && $code === 200) {
      $j = json_decode($resp, true);
      if (is_array($j) && !empty($j['tenantId'])) {
        json_out(200, ['provider'=>'salesforce','userRef'=>$u,'tenantId'=>$j['tenantId']]);
      }
    }
    err(404, 'tenant_not_found_for_user', ['userRef'=>$u]);
  }  // GET /health
  if ($method === 'GET' && $sub === '/health') {
    $ver = getenv('MCP_VERSION') ?: 'dev';
    $sha = getenv('MCP_COMMIT') ?: null;
    json_out(200, ['ok'=>true,'service'=>'mcp','version'=>$ver,'commit'=>$sha,'time'=>gmdate('c')]);
  }  err(404, 'not_found');} catch (Throwable $e) {
  $msg   = $e->getMessage();
  $class = get_class($e);
  $safe  = mb_substr($msg, 0, 300);
  $ms    = (int) round((microtime(true) - $__t0) * 1000);  if (strpos($msg, 'Contact not found') !== false) {
    mcp_log('error', ['type'=>'not_found','ex'=>$class,'detail'=>$safe,'ms'=>$ms]);
    err(404, 'not_found', ['detail'=>$safe]);
  }  if (strpos($msg, 'Failed to obtain Salesforce token') !== false) {
    mcp_log('error', ['type'=>'provider_unavailable','ex'=>$class,'detail'=>$safe,'ms'=>$ms]);
    err(502, 'provider_unavailable');
  }  mcp_log('error', ['type'=>'server_error','ex'=>$class,'detail'=>$safe,'ms'=>$ms]);
  json_out(500, ['error'=>'server_error','detail'=>$safe]);
}
