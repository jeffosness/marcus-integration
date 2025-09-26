<?php
declare(strict_types=1);

/**
 * MCP Read-only endpoints served by the oauth (Apache/PHP) container.
 * Supports BOTH:
 *   /mcp/providers/...
 *   /mcp/index.php/providers/...
 */

require_once '/app/src/mcp/http_util.php';
require_once '/app/src/mcp/provider_factory_read.php';


function mcp_resolve_tenant_for_user(string $userRef): ?string {
  $statusUrl = 'http://localhost/auth_sf_status.php?provider=salesforce&userId=' . rawurlencode($userRef);
  $ch = curl_init($statusUrl);
  curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_TIMEOUT => 5,
  ]);
  $resp = curl_exec($ch);
  $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if ($resp !== false && $code === 200) {
    $j = json_decode($resp, true);
    if (is_array($j) && !empty($j['tenantId'])) {
      return (string)$j['tenantId'];
    }
  }
  return null; // not connected
}




$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path   = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$__t0 = microtime(true); // request start time
// Always log when the request finishes (even after exceptions/exits)
register_shutdown_function(function() use ($__t0) {
  $ms = (int) round((microtime(true) - $__t0) * 1000);
  // http_response_code() returns the final status that was set
  mcp_log('req_done', ['status' => http_response_code(), 'ms' => $ms]);
});


// base prefix
$prefix = '/mcp';
if (strpos($path, $prefix) !== 0) err(404, 'not_found');

// subpath after /mcp
$sub = substr($path, strlen($prefix)); // could be '/providers/...' OR '/index.php/providers/...'

// if the URL included index.php, strip it
if (strpos($sub, '/index.php') === 0) {
  $sub = substr($sub, strlen('/index.php'));
  if ($sub === '') $sub = '/';
}

// internal auth header required
require_internal_secret();
header('X-Request-Id: ' . mcp_request_id()); 
mcp_log('req_start', ['sub' => $sub]);



// 405 guard: these endpoints are GET-only for now
$readOnlyGetRoutes = [
  '#^/providers/salesforce/status$#',
  '#^/providers/salesforce/contacts/search$#',
  '#^/providers/salesforce/contacts/[A-Za-z0-9]{15,18}$#',
  '#^/providers/salesforce/objects$#',
  '#^/providers/salesforce/objects/[a-z_]+/fields$#i',
  '#^/providers/salesforce/objects/[a-z_]+/fields/search$#i',
  '#^/providers/salesforce/bootstrap$#',
  '#^/tenant/resolve$#',
  '#^/health$#',
  '#^/actions/catalog$#',
  '#^/actions/salesforce$#',
  '#^/tools/catalog$#',
  '#^/tools/salesforce$#',
];

$matchesReadOnlyGet = false;
foreach ($readOnlyGetRoutes as $re) {
    if (preg_match($re, $sub)) { $matchesReadOnlyGet = true; break; }
}
if ($matchesReadOnlyGet && $method !== 'GET') {
    mcp_log('method_not_allowed', ['route' => $sub, 'method' => $method]);
    header('Allow: GET');
    err(405, 'method_not_allowed');
}



// inputs  <-- move up
$userRef = $_GET['user'] ?? 'marcus-user-demo';

// Decide if this request is a WRITE (stricter caps) or READ (looser)
$isQueryRead = ($method === 'POST' && $sub === '/providers/salesforce/query');
$isWrite = (!$isQueryRead) && (
            ($method !== 'GET')
         || preg_match('#^/providers/[^/]+/(contacts|leads|accounts)/(create|update|upsert|delete)\b#', $sub)
          );

// Load knobs from env (with sane defaults)
$RL_USER_BURST  = (int) (getenv($isWrite ? 'MCP_RL_USER_BURST_WRITE'  : 'MCP_RL_USER_BURST_READ')  ?: ($isWrite ? 6   : 30));
$RL_USER_WIN    = (int) (getenv($isWrite ? 'MCP_RL_USER_WIN_WRITE'    : 'MCP_RL_USER_WIN_READ')    ?: 10);
$RL_ORG_BURST   = (int) (getenv($isWrite ? 'MCP_RL_ORG_BURST_WRITE'   : 'MCP_RL_ORG_BURST_READ')   ?: ($isWrite ? 30  : 150));
$RL_ORG_WIN     = (int) (getenv($isWrite ? 'MCP_RL_ORG_WIN_WRITE'     : 'MCP_RL_ORG_WIN_READ')     ?: 10);
$RL_ORG_AVG     = (int) (getenv($isWrite ? 'MCP_RL_ORG_AVG_WRITE'     : 'MCP_RL_ORG_AVG_READ')     ?: ($isWrite ? 120 : 600));
$RL_ORG_AVG_WIN = (int) (getenv($isWrite ? 'MCP_RL_ORG_AVG_WIN_WRITE' : 'MCP_RL_ORG_AVG_WIN_READ') ?: 300);

// Optional org key (for org-wide limits)
$org = getenv('TENANT_SF_ORG_ID') ?: null;

// Apply limits (skip /health)
if ($sub !== '/health') {
  mcp_rate_limit("sf:$userRef:$sub", $RL_USER_BURST, $RL_USER_WIN);
  if ($org) {
    mcp_rate_limit("sf:org:$org:$sub", $RL_ORG_BURST, $RL_ORG_WIN);
    mcp_rate_limit("sf:org:$org:avg",  $RL_ORG_AVG,   $RL_ORG_AVG_WIN);
  }
}



try {
  $prov = ProviderFactoryRead::salesforce($userRef);

// /providers/salesforce/query  (READ via POST for JSON body)
if ($method === 'POST' && $sub === '/providers/salesforce/query') {
  $raw = file_get_contents('php://input');
  $body = json_decode($raw, true);
  if (!is_array($body)) { err(400, 'invalid_json'); return; }

  $u       = (string)($body['user']   ?? $userRef);
  $object  = (string)($body['object'] ?? '');
  $select  = is_array($body['select'] ?? null) ? $body['select'] : null;
  $where   = is_array($body['where']  ?? null) ? $body['where']  : [];
  $orderBy = is_array($body['orderBy']?? null) ? $body['orderBy'] : null;
  $limit   = isset($body['limit'])  ? max(1, min(100, (int)$body['limit'])) : 25;
  $offset  = isset($body['offset']) ? max(0, (int)$body['offset']) : 0;

  try {
    $result = $prov->queryObjectRecords($u, $object, $select, $where, $orderBy, $limit, $offset);
    $rows       = $result['records']   ?? [];
    $totalSize  = (int)($result['totalSize'] ?? 0);
    $hasMore    = ($offset + $limit) < $totalSize;
    $nextOffset = $hasMore ? ($offset + $limit) : null;

    mcp_log('query_ok', [
      'provider' => 'salesforce',
      'object'   => $object,
      'limit'    => $limit,
      'offset'   => $offset,
      'count'    => count($rows),
      'total'    => $totalSize,
    ]);

    json_out(200, [
      'provider'   => 'salesforce',
      'userRef'    => $u,
      'object'     => $object,
      'totalSize'  => $totalSize,
      'limit'      => $limit,
      'offset'     => $offset,
      'hasMore'    => $hasMore,
      'nextOffset' => $nextOffset,
      'records'    => $rows
    ]);
    return;
  } catch (InvalidArgumentException $e) {
    err(400, 'bad_query', ['detail'=>$e->getMessage()]); return;
  } catch (Throwable $e) {
    mcp_log('error', ['type'=>'query_error','detail'=>mb_substr($e->getMessage(),0,300)]);
    err(500, 'server_error'); return;
  }
}



// /tools/catalog  -> array of manifests (for now just Salesforce)
if ($method === 'GET' && $sub === '/tools/catalog') {
  $file = '/app/src/mcp/tools/salesforce.tools.json';
  if (!is_file($file)) err(500, 'tools_missing', ['path' => $file]);

  $raw = file_get_contents($file);
  $j = json_decode($raw, true);
  if (!is_array($j)) err(500, 'tools_invalid_json');

  json_out(200, ['manifests' => [$j]]);
  return;
}

// /tools/salesforce -> the single manifest
if ($method === 'GET' && $sub === '/tools/salesforce') {
  $file = '/app/src/mcp/tools/salesforce.tools.json';
  if (!is_file($file)) err(500, 'tools_missing', ['path' => $file]);

  // stream the file verbatim
  header('Content-Type: application/json');
  readfile($file);
  exit;
}


// /actions/catalog  -> array of action manifests (for now just Salesforce)
if ($method === 'GET' && $sub === '/actions/catalog') {
  $file = '/app/src/mcp/actions/salesforce.actions.json';
  if (!is_file($file)) err(500, 'actions_missing', ['path' => $file]);

  $raw = file_get_contents($file);
  $j = json_decode($raw, true);
  if (!is_array($j)) err(500, 'actions_invalid_json');

  json_out(200, ['manifests' => [$j]]);
  return;
}

// /actions/salesforce -> the single Salesforce actions manifest
if ($method === 'GET' && $sub === '/actions/salesforce') {
  $file = '/app/src/mcp/actions/salesforce.actions.json';
  if (!is_file($file)) err(500, 'actions_missing', ['path' => $file]);

  header('Content-Type: application/json');
  readfile($file);
  exit;
}




  // /providers/salesforce/status
  if ($method === 'GET' && $sub === '/providers/salesforce/status') {
    $res = $prov->getAuthStatus($userRef);
    $connected = is_array($res)
  ? ($res['isConnected'] ?? null)
  : (property_exists($res, 'isConnected') ? $res->isConnected : null);
$ms = (int) round((microtime(true) - $__t0) * 1000);
mcp_log('status_ok', ['provider' => 'salesforce', 'isConnected' => $connected, 'ms' => $ms]);

    json_out(200, $res);
  }

  // /providers/salesforce/contacts/search
  if ($method === 'GET' && $sub === '/providers/salesforce/contacts/search') {
    $q      = $_GET['q']      ?? null;
    $email  = $_GET['email']  ?? null;
    $phone  = $_GET['phone']  ?? null;
    $limit  = isset($_GET['limit'])  ? max(1, (int)$_GET['limit'])   : 25;
    $offset = isset($_GET['offset']) ? max(0, (int)$_GET['offset'])  : 0;

    // NEW: start log
    mcp_log('search_start', [
      'provider' => 'salesforce',
      'q' => $q, 'email' => $email, 'phone' => $phone,
      'limit' => $limit, 'offset' => $offset
    ]);

    $res = $prov->searchContacts($userRef, new SearchQuery(
      q: $q ?: null,
      email: $email ?: null,
      phone: $phone ?: null,
      limit: $limit,
      offset: $offset
    ));

    // NEW: success log (count)
    $ms = (int) round((microtime(true) - $__t0) * 1000);
    mcp_log('search_ok', [
      'provider' => 'salesforce',
      'count' => is_array($res) ? count($res) : null,
      'ms' => $ms
    ]);

    json_out(200, $res);
  }


// /providers/salesforce/activities  (WRITE)
if ($method === 'POST' && $sub === '/providers/salesforce/activities') {
  // Parse JSON body
  $raw = file_get_contents('php://input');
  $in = json_decode($raw, true);
  if (!is_array($in)) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid_json', 'raw' => $raw]);
    exit;
  }
if (isset($in['user']) && is_string($in['user']) && $in['user'] !== '') { $userRef = $in['user']; }

  // Canonical fields
  $subject   = isset($in['subject']) ? trim((string)$in['subject']) : '';
  $status    = trim((string)($in['status'] ?? 'Completed'));
  $activity  = trim((string)($in['activity_date'] ?? gmdate('Y-m-d')));
  $whoId     = trim((string)($in['who_id'] ?? ($in['contact_id'] ?? '')));
  $whatId    = trim((string)($in['what_id'] ?? ''));
  $callType  = isset($in['call_type']) ? trim((string)$in['call_type']) : null;
  $disp      = isset($in['call_disposition']) ? trim((string)$in['call_disposition']) : null;
  $dur       = isset($in['call_duration']) ? (int)$in['call_duration'] : null;
  $desc      = isset($in['description']) ? (string)$in['description'] : '';
  $calledNum = isset($in['called_number']) ? trim((string)$in['called_number']) : null;


// Subject templating via env (fallback default)
$template = getenv('MCP_SUBJECT_TEMPLATE');
if (!$template) {
  // try /app/.env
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
if (!$template) { $template = 'Marcus Call: {disposition}'; }

// Auto-subject if none provided
if ($subject === '') {
  $dispVal = ($disp !== null && $disp !== '') ? $disp : 'Unknown';
  $replFrom = ['{disposition}', '{type}', '{duration}', '{number}', '{date}'];
  $replTo   = [
    $dispVal,
    $callType ?: '',
    ($dur !== null ? (string)$dur : ''),
    $calledNum ?: '',
    $activity
  ];
  $subject = str_replace($replFrom, $replTo, $template);
  // collapse any double spaces that templating might create
  $subject = trim(preg_replace('/\s+/', ' ', $subject));
}


// Auto-subject if none provided: "Marcus Call: {CallDisposition|Unknown}"
if ($subject === '' || strtolower($subject) === 'marcus call') {
  $subject = 'Marcus Call: ' . (($disp !== null && $disp !== '') ? $disp : 'Unknown');
}


  if ($whoId === '' && $whatId === '') {
    http_response_code(400);
    echo json_encode(['error' => 'missing_target', 'hint' => 'Provide who_id (Lead/Contact) or what_id (Account/Opportunity/etc).']);
    exit;
  }
  if ($calledNum !== null && $calledNum !== '') {
    $desc = rtrim($desc . "\nCalled Number: " . $calledNum);
  }

  // Get a Salesforce token (fixed tenant for now; next step we’ll resolve via ?user=)
require_once '/app/src/lib/token_client.php';
$tenantId = mcp_resolve_tenant_for_user($userRef);
if (!$tenantId) {
  err(401, 'user_not_connected', ['userRef' => $userRef]);
}
$t = get_fresh_token($tenantId);
  if (!isset($t['instance_url'], $t['access_token'])) {
    http_response_code(502);
    echo json_encode(['error' => 'token_error', 'detail' => $t], JSON_UNESCAPED_SLASHES);
    exit;
  }

  $instance = rtrim($t['instance_url'], '/');
  $access   = $t['access_token'];

  $payload = [
    'Subject'      => $subject,
    'Status'       => $status,
    'ActivityDate' => $activity,
    'Description'  => $desc,
    'TaskSubtype'  => 'Call', 


  ];
  if ($whoId !== '')  { $payload['WhoId']  = $whoId; }
  if ($whatId !== '') { $payload['WhatId'] = $whatId; }
  if ($callType !== null && $callType !== '')  { $payload['CallType'] = $callType; }
  if ($disp !== null && $disp !== '')          { $payload['CallDisposition'] = $disp; }
  if ($dur !== null && $dur > 0)               { $payload['CallDurationInSeconds'] = $dur; }

  $url = $instance . '/services/data/v61.0/sobjects/Task/';
  $h = [
    'Authorization: Bearer ' . $access,
    'Accept: application/json',
    'Content-Type: application/json'
  ];

  $ch = curl_init($url);
  curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
  curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
  curl_setopt($ch, CURLOPT_POST, true);
  curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
  $body = curl_exec($ch);
  $err  = curl_error($ch);
  $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
  curl_close($ch);

  if ($err) {
    http_response_code(502);
    echo json_encode(['error' => 'curl_error', 'detail' => $err], JSON_UNESCAPED_SLASHES);
    exit;
  }

  if ($code === 201) {
    http_response_code(201);
    echo $body; // {"id":"...","success":true,"errors":[]}
    exit;
  }

  http_response_code($code ?: 502);
  echo ($body !== false && $body !== null && $body !== '') ? $body : json_encode(['error' => 'empty_response']);
  exit;
}



// /providers/salesforce/contacts/{id}
if ($method === 'GET' && preg_match('#^/providers/salesforce/contacts/([A-Za-z0-9]{15,18})$#', $sub, $m)) {
    $id = $m[1];

    // NEW: start log
    mcp_log('get_contact_start', ['provider' => 'salesforce', 'id' => $id]);

    $res = $prov->getContactById($userRef, $id);

    // NEW: success log (basic fields)
    $name = is_array($res) ? ($res['displayName'] ?? null)
                           : (property_exists($res, 'displayName') ? $res->displayName : null);
    $ms = (int) round((microtime(true) - $__t0) * 1000);
    mcp_log('get_contact_ok', ['provider' => 'salesforce', 'id' => $id, 'displayName' => $name, 'ms' => $ms]);

    json_out(200, $res);
}


  // -------------------------------------------------------------------
  // Schema discovery (read-only for now)
  // -------------------------------------------------------------------

  // /providers/salesforce/objects
  if ($method === 'GET' && $sub === '/providers/salesforce/objects') {
    $res = $prov->listObjects($userRef);
    mcp_log('schema_objects_ok', ['provider' => 'salesforce', 'count' => count($res['objects'] ?? [])]);
    json_out(200, [
      'provider' => 'salesforce',
      'userRef'  => $userRef,
      'objects'  => $res['objects'] ?? [],
    ]);
  }

  // /providers/salesforce/objects/{object}/fields
  if ($method === 'GET' && preg_match('#^/providers/salesforce/objects/([a-z]+(?:_[a-z]+)*)/fields$#i', $sub, $m)) {
    $object = strtolower($m[1]);
    try {
      $desc = $prov->describeObjectFields($userRef, $object);
      mcp_log('schema_fields_ok', ['provider' => 'salesforce', 'object' => $object, 'count' => count($desc['fields'] ?? [])]);
      json_out(200, $desc);
    } catch (InvalidArgumentException $e) {
      err(400, 'unknown_object', ['object' => $object]);
    }
  }

  // /providers/salesforce/objects/{object}/fields/search?q=...
  if ($method === 'GET' && preg_match('#^/providers/salesforce/objects/([a-z]+(?:_[a-z]+)*)/fields/search$#i', $sub, $m)) {
    $object = strtolower($m[1]);
    $q = trim((string)($_GET['q'] ?? ''));
    try {
      $matches = $prov->searchObjectFields($userRef, $object, $q);
      mcp_log('schema_field_search_ok', ['provider' => 'salesforce', 'object' => $object, 'q' => $q, 'count' => count($matches['matches'] ?? [])]);
      json_out(200, $matches);
    } catch (InvalidArgumentException $e) {
      err(400, 'unknown_object', ['object' => $object]);
    }
  }



// /providers/salesforce/bootstrap?user=<userRef>
if ($method === 'GET' && $sub === '/providers/salesforce/bootstrap') {
  $u = $_GET['user'] ?? 'marcus-user-demo';

  // 1) Resolve tenant for this user (source of truth for "connected")
  $tenantId = mcp_resolve_tenant_for_user($u);
  if (!$tenantId) {
    $authUrl = 'https://oauth.phoneburner.biz/auth_sf_begin.php?userId=' . rawurlencode($u);
    mcp_log('bootstrap_auth_required', ['provider'=>'salesforce','userRef'=>$u]);
json_out(200, [
  'provider'     => 'salesforce',
  'userRef'      => $u,
  'isConnected'  => false,
  'authUrl'      => $authUrl,
  'recheckUrl'   => '/mcp/index.php/providers/salesforce/bootstrap?user=' . rawurlencode($u),
  'actionsUrl'   => '/mcp/index.php/actions/salesforce',
  'toolsUrl'     => '/mcp/index.php/tools/salesforce',
  'message'      => 'User not connected. Redirect user to authUrl to sign in.'
]);
    return;
  }

  // 2) Tenant exists ? verify token by probing limits using the real tenantId
  //    (Do NOT rely on any env fallback here.)
  require_once '/app/src/lib/crm/SalesforceReadProvider.php';
  $probe = new SalesforceReadProvider($tenantId);
  $status = $probe->getAuthStatus($u); // returns AuthStatus DTO

  if (!$status->isConnected) {
    // Token is missing/expired/invalid ? ask to re-auth
    $authUrl = 'https://oauth.phoneburner.biz/auth_sf_begin.php?userId=' . rawurlencode($u);
    mcp_log('bootstrap_token_invalid', ['provider'=>'salesforce','userRef'=>$u, 'tenantId'=>$tenantId]);
    json_out(200, [
      'provider'     => 'salesforce',
      'userRef'      => $u,
      'isConnected'  => false,
      'authUrl'      => $authUrl,
      'recheckUrl'   => '/mcp/index.php/providers/salesforce/bootstrap?user=' . rawurlencode($u),
      'message'      => 'Access expired or invalid. Redirect user to authUrl to re-connect.'
    ]);
    return;
  }

  // 3) Connected ? return supported objects
  // You can call listObjects() from $probe (same tenant) or $prov; using $probe is safest.
  $objects = $probe->listObjects($u)['objects'] ?? [];
// Optional describes: &describe=contact,lead OR &expand=describes (contact+lead+account)
$expand   = $_GET['expand']   ?? '';
$describe = $_GET['describe'] ?? '';
$toDescribe = [];

if ($expand === 'describes') {
  $toDescribe = ['contact','lead','account'];
} elseif ($describe !== '') {
  foreach (explode(',', $describe) as $o) {
    $o = strtolower(trim($o));
    if (in_array($o, ['contact','lead','account'], true)) {
      $toDescribe[] = $o;
    }
  }
}
$describes = null;
if ($toDescribe) {
  $describes = [];
  foreach ($toDescribe as $obj) {
    $describes[$obj] = $probe->describeObjectFields($u, $obj);
  }
}


mcp_log('bootstrap_ok', ['provider'=>'salesforce','userRef'=>$u,'tenantId'=>$tenantId,'objects'=>count($objects)]);

$out = [
  'provider'    => 'salesforce',
  'userRef'     => $u,
  'isConnected' => true,
  'tenantId'    => $tenantId,
  'objects'     => $objects,
  'actionsUrl'  => '/mcp/index.php/actions/salesforce',
  'toolsUrl'    => '/mcp/index.php/tools/salesforce'
];
if ($describes !== null) { $out['describes'] = $describes; }
json_out(200, $out);
return;
}





  // /tenant/resolve?provider=salesforce&user=<userRef>
  if ($method === 'GET' && $sub === '/tenant/resolve') {
    $prov = $_GET['provider'] ?? 'salesforce';
    if ($prov !== 'salesforce') err(400, 'unknown_provider');

    $u = $_GET['user'] ?? 'marcus-user-demo';
    $statusUrl = 'http://localhost/auth_sf_status.php?provider=salesforce&userId=' . rawurlencode($u);

    $ch = curl_init($statusUrl);
    curl_setopt_array($ch, [
      CURLOPT_RETURNTRANSFER => true,
      CURLOPT_TIMEOUT => 5,
    ]);
    $resp = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($resp !== false && $code === 200) {
      $j = json_decode($resp, true);
      if (is_array($j) && !empty($j['tenantId'])) {
        json_out(200, ['provider'=>'salesforce','userRef'=>$u,'tenantId'=>$j['tenantId']]);
      }
    }
    err(404, 'tenant_not_found_for_user', ['userRef'=>$u]);
  }

// /health  (auth-required)
if ($method === 'GET' && $sub === '/health') {
  $ver = getenv('MCP_VERSION') ?: 'dev';
  $sha = getenv('MCP_COMMIT') ?: null;
  json_out(200, ['ok' => true, 'service' => 'mcp', 'version' => $ver, 'commit' => $sha, 'time' => gmdate('c')]);
}



  err(404, 'not_found');
} catch (Throwable $e) {
  $msg   = $e->getMessage();
  $class = get_class($e);
  $safe  = mb_substr($msg, 0, 300); // trim to avoid huge logs

  $ms = (int) round((microtime(true) - $__t0) * 1000);

if (strpos($msg, 'Contact not found') !== false) {
  mcp_log('error', ['type' => 'not_found', 'ex' => $class, 'detail' => $safe, 'ms' => $ms]);
  err(404, 'not_found', ['detail' => $safe]);
}

if (strpos($msg, 'Failed to obtain Salesforce token') !== false) {
  mcp_log('error', ['type' => 'provider_unavailable', 'ex' => $class, 'detail' => $safe, 'ms' => $ms]);
  err(502, 'provider_unavailable');
}

mcp_log('error', ['type' => 'server_error', 'ex' => $class, 'detail' => $safe, 'ms' => $ms]);
json_out(500, ['error' => 'server_error', 'detail' => $safe]);
}
