<?php declare(strict_types=1);

/**
 * Canonical shapes returned by CRM providers.
 *
 * Query result shape:
 * [
 *   'ok'      => bool,           // true on success
 *   'count'   => int,            // number of records
 *   'records' => array,          // list<array> (field names as returned)
 *   'raw'     => mixed,          // provider raw decoded payload (for debug)
 *   'error'   => ?string,        // present when ok=false
 * ]
 *
 * Update (mutation) result shape:
 * [
 *   'ok'     => bool,
 *   'id'     => string,          // target id
 *   'status' => int,             // HTTP-like status (e.g., 204 success)
 *   'raw'    => mixed,           // provider raw decoded payload (often null on 204)
 *   'error'  => ?string,         // present when ok=false
 * ]
 */
final class Shapes
{
    public static function isQueryResult(array $r): bool
    {
        if (!array_key_exists('ok', $r) || !is_bool($r['ok'])) return false;
        if (!array_key_exists('count', $r) || !is_int($r['count'])) return false;
        if (!array_key_exists('records', $r) || !is_array($r['records'])) return false;
        if (!array_key_exists('raw', $r)) return false;
        if ($r['ok'] === false && !array_key_exists('error', $r)) return false;
        return true;
    }

    public static function isUpdateResult(array $r): bool
    {
        if (!array_key_exists('ok', $r) || !is_bool($r['ok'])) return false;
        if (!array_key_exists('id', $r) || !is_string($r['id'])) return false;
        if (!array_key_exists('status', $r) || !is_int($r['status'])) return false;
        if (!array_key_exists('raw', $r)) return false;
        if ($r['ok'] === false && !array_key_exists('error', $r)) return false;
        return true;
    }
}
