<?php declare(strict_types=1);

require_once __DIR__ . '/../token_client.php';
require_once __DIR__ . '/CRMProviderInterface.php';

class SalesforceProvider implements CRMProviderInterface
{
    private string $tenantId;
    private string $apiVersion;
    private ?array $token = null;

    public function __construct(string $tenantId, string $apiVersion = 'v61.0')
    {
        $this->tenantId   = $tenantId;
        $this->apiVersion = $apiVersion;
    }

    public function getTenantId(): string  { return $this->tenantId; }
    public function getApiVersion(): string { return $this->apiVersion; }

    // ---- Phase C/D methods ----

    public function query(string $soql): array
    {
        try {
            $t = $this->getFreshToken();
            $base = rtrim($t['instance_url'] ?? '', '/');
            if ($base === '') {
                return ['ok' => false, 'count' => 0, 'records' => [], 'raw' => [], 'error' => 'Missing instance_url in token'];
            }

            $endpoint = $base . "/services/data/{$this->apiVersion}/query?q=" . rawurlencode($soql);
            $resp = $this->httpGet($endpoint, $t['access_token']);

            $code = $resp['code'];
            $body = $resp['json'];

            if ($code !== 200) {
                $err = is_array($body) ? json_encode($body) : (string)$body;
                return ['ok' => false, 'count' => 0, 'records' => [], 'raw' => $body ?? [], 'error' => "HTTP $code: $err"];
            }

            $records = isset($body['records']) && is_array($body['records']) ? $body['records'] : [];
            foreach ($records as &$r) {
                if (is_array($r) && array_key_exists('attributes', $r)) {
                    unset($r['attributes']);
                }
            }

            return [
                'ok'      => true,
                'count'   => (int)($body['totalSize'] ?? count($records)),
                'records' => $records,
                'raw'     => $body,
            ];
        } catch (\Throwable $e) {
            return ['ok' => false, 'count' => 0, 'records' => [], 'raw' => [], 'error' => $e->getMessage()];
        }
    }

    public function updateContact(string $id, array $fields): array
    {
        try {
            $t = $this->getFreshToken();
            $base = rtrim($t['instance_url'] ?? '', '/');
            if ($base === '') {
                return ['ok' => false, 'id' => $id, 'status' => 0, 'raw' => [], 'error' => 'Missing instance_url in token'];
            }

            $endpoint = $base . "/services/data/{$this->apiVersion}/sobjects/Contact/" . rawurlencode($id);
            $resp = $this->httpPatch($endpoint, $t['access_token'], $fields);

            $code = $resp['code'];
            $body = $resp['json'];

            if ($code === 204) {
                return ['ok' => true, 'id' => $id, 'status' => $code, 'raw' => null];
            }

            $err = is_array($body) ? json_encode($body) : (string)$body;
            return ['ok' => false, 'id' => $id, 'status' => $code, 'raw' => $body, 'error' => "HTTP $code: $err"];
        } catch (\Throwable $e) {
            return ['ok' => false, 'id' => $id, 'status' => 0, 'raw' => [], 'error' => $e->getMessage()];
        }
    }

    /**
     * Create a Task tied to a Contact (Phase D).
     * $data supports:
     *   subject, status, description,
     *   task_subtype ('Call'), call_type ('Outbound'|'Inbound'),
     *   call_disposition, call_duration_seconds (int), activity_date ('YYYY-MM-DD')
     */
    public function createTaskOrCallLog(string $contactId, array $data): array
    {
        try {
            $t = $this->getFreshToken();
            $base = rtrim($t['instance_url'] ?? '', '/');
            if ($base === '') {
                return ['ok' => false, 'status' => 0, 'raw' => [], 'error' => 'Missing instance_url in token'];
            }

            $payload = [
                'WhoId'   => $contactId,
                'Subject' => (string)($data['subject'] ?? 'Marcus call'),
                'Status'  => (string)($data['status'] ?? 'Completed'),
            ];
            if (array_key_exists('description', $data)) {
                $payload['Description'] = (string)$data['description'];
            }

            // Optional call-related fields
            if (array_key_exists('call_type', $data)) {
                $payload['CallType'] = (string)$data['call_type']; // 'Outbound' | 'Inbound'
            }
            if (array_key_exists('call_disposition', $data)) {
                $payload['CallDisposition'] = (string)$data['call_disposition'];
            }
            if (array_key_exists('call_duration_seconds', $data)) {
                $payload['CallDurationInSeconds'] = (int)$data['call_duration_seconds'];
            }
            if (array_key_exists('activity_date', $data)) {
                $payload['ActivityDate'] = (string)$data['activity_date']; // YYYY-MM-DD
            }

            // TaskSubtype: ensure it's 'Call' if any call_* provided, or let caller force it
            if (!empty($data['task_subtype'])) {
                $payload['TaskSubtype'] = (string)$data['task_subtype'];
            } else {
                $hasCallFields = isset($data['call_type']) || isset($data['call_disposition']) || isset($data['call_duration_seconds']);
                if ($hasCallFields) {
                    $payload['TaskSubtype'] = 'Call';
                }
            }

            $endpoint = $base . "/services/data/{$this->apiVersion}/sobjects/Task";
            $resp = $this->httpPost($endpoint, $t['access_token'], $payload);

            $code = $resp['code'];
            $body = $resp['json'];

            // On success, SF returns 201 and {"id":"...","success":true,"errors":[]}
            if ($code === 201 && is_array($body) && !empty($body['id'])) {
                return ['ok' => true, 'id' => (string)$body['id'], 'status' => $code, 'raw' => $body];
            }

            $err = is_array($body) ? json_encode($body) : (string)$body;
            return ['ok' => false, 'status' => $code, 'raw' => $body, 'error' => "HTTP $code: $err"];
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'raw' => [], 'error' => $e->getMessage()];
        }
    }

    // ---- Internals ----

    private function getFreshToken(): array
    {
        if ($this->token !== null) {
            return $this->token;
        }
        $t = get_fresh_token($this->tenantId);
        if (!is_array($t) || empty($t['access_token'])) {
            throw new \RuntimeException('Unable to fetch access token for tenant ' . $this->tenantId);
        }
        $this->token = $t;
        return $t;
    }

    private function httpGet(string $url, string $accessToken): array
    {
        $h = [
            'Authorization: Bearer ' . $accessToken,
            'Accept: application/json',
        ];
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        $json = null;
        if ($body !== false && $body !== null) {
            $decoded = json_decode($body, true);
            $json = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $body;
        }

        if ($body === false) {
            return ['code' => $code ?: 0, 'json' => ['curl_error' => $err ?: 'unknown']];
        }
        return ['code' => $code ?: 0, 'json' => $json];
    }

    private function httpPatch(string $url, string $accessToken, array $payload): array
    {
        $h = [
            'Authorization: Bearer ' . $accessToken,
            'Accept: application/json',
            'Content-Type: application/json',
        ];
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_CUSTOMREQUEST, 'PATCH');
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        $json = null;
        if ($body !== false && $body !== null && $body !== '') {
            $decoded = json_decode($body, true);
            $json = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $body;
        }

        if ($body === false) {
            return ['code' => $code ?: 0, 'json' => ['curl_error' => $err ?: 'unknown']];
        }
        return ['code' => $code ?: 0, 'json' => $json];
    }

    private function httpPost(string $url, string $accessToken, array $payload): array
    {
        $h = [
            'Authorization: Bearer ' . $accessToken,
            'Accept: application/json',
            'Content-Type: application/json',
        ];
        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $h);
        $body = curl_exec($ch);
        $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);

        $json = null;
        if ($body !== false && $body !== null && $body !== '') {
            $decoded = json_decode($body, true);
            $json = (json_last_error() === JSON_ERROR_NONE) ? $decoded : $body;
        }

        if ($body === false) {
            return ['code' => $code ?: 0, 'json' => ['curl_error' => $err ?: 'unknown']];
        }
        return ['code' => $code ?: 0, 'json' => $json];
    }
}
