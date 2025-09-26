<?php
declare(strict_types=1);

function envv(string $k, ?string $d=null): ?string {
  $v = getenv($k);
  return ($v===false || $v==='') ? $d : $v;
}

function json_out(int $code, mixed $data): void {
  http_response_code($code);
  header('Content-Type: application/json');
  echo json_encode($data, JSON_UNESCAPED_SLASHES);
  exit;
}

function err(int $code, string $msg, array $extra = []): void {
  json_out($code, array_merge(['error'=>$msg], $extra));
}

function require_internal_secret(): void {
  $expected = envv('TOKEN_SERVICE_SHARED_SECRET');
  if (!$expected) err(500, 'server_misconfig', ['detail'=>'missing TOKEN_SERVICE_SHARED_SECRET']);

  // header retrieval works both on Apache/FPM
  $h = $_SERVER['HTTP_X_INTERNAL_AUTH'] ?? null;
  if (!$h || !hash_equals($expected, $h)) {
    err(401, 'unauthorized');
  }
}



// ===== Correlation + logging helpers (append-only, safe) =====

/** Returns a correlation/request id: X-Request-Id, X-Correlation-Id, or generated UUIDv4. */
function mcp_request_id(): string {
    static $rid = null;
    if ($rid !== null) return $rid;

    foreach (['HTTP_X_REQUEST_ID','HTTP_X_CORRELATION_ID'] as $h) {
        if (!empty($_SERVER[$h])) {
            $rid = trim((string)$_SERVER[$h]);
            if ($rid !== '') return $rid;
        }
    }
    // Generate UUIDv4
    $b = random_bytes(16);
    $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
    $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
    $hex = bin2hex($b);
    $rid = substr($hex,0,8).'-'.substr($hex,8,4).'-'.substr($hex,12,4).'-'.substr($hex,16,4).'-'.substr($hex,20,12);
    return $rid;
}

/** Logs a single structured line to Apache error log (stderr). */
function mcp_log(string $event, array $ctx = []): void {
    $rec = [
        'ts'     => gmdate('c'),
        'evt'    => $event,
        'rid'    => mcp_request_id(),
        'method' => $_SERVER['REQUEST_METHOD'] ?? null,
        'path'   => parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH),
        'user'   => $_GET['user'] ?? null,
    ];
    foreach ($ctx as $k => $v) $rec[$k] = $v;
    error_log('[mcp] ' . json_encode($rec, JSON_UNESCAPED_SLASHES));
}


// --- Tiny file-based rate limiter (per key) ---
function mcp_rate_limit(string $key, int $limit, int $windowSec): void {
  $dir = '/tmp/mcp_rl';
  if (!is_dir($dir)) @mkdir($dir, 0777, true);
  $file = $dir.'/'.sha1($key).'.json';

  $now = time();
  $data = ['start' => $now, 'count' => 0];

  $fh = @fopen($file, 'c+');
  if ($fh === false) {
    // If we can't open the file, fail open (no rate limit)
    return;
  }
  try {
    if (!flock($fh, LOCK_EX)) { fclose($fh); return; }

    // read current
    $raw = stream_get_contents($fh);
    if ($raw !== false && $raw !== '') {
      $j = json_decode($raw, true);
      if (is_array($j) && isset($j['start'], $j['count'])) $data = $j;
    }

    // window check
    $elapsed = $now - (int)$data['start'];
    if ($elapsed >= $windowSec) {
      $data = ['start' => $now, 'count' => 0];
    }

    // evaluate
    if ((int)$data['count'] >= $limit) {
      $retry = max(1, $windowSec - $elapsed);
      header('Retry-After: '.$retry);
      err(429, 'rate_limited', ['key'=>$key, 'limit'=>$limit, 'windowSec'=>$windowSec, 'retryAfter'=>$retry]);
    }

    // increment & write back
    $data['count'] = (int)$data['count'] + 1;
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($data));
    fflush($fh);
    flock($fh, LOCK_UN);
    fclose($fh);
  } catch (\Throwable $e) {
    @flock($fh, LOCK_UN);
    @fclose($fh);
    // fail open on any error
  }
}
