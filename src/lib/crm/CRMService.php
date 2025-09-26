<?php declare(strict_types=1);

require_once __DIR__ . '/CRMProviderInterface.php';

/**
 * Thin façade exposing intention-revealing operations on top of a CRM provider.
 */
final class CRMService
{
    private CRMProviderInterface $provider;

    public function __construct(CRMProviderInterface $provider)
    {
        $this->provider = $provider;
    }

    /** @return array{ok:bool, count:int, records:array, raw:mixed, error?:string} */
    public function findRecentContacts(int $limit = 3): array
    {
        $limit = max(1, min($limit, 50));
        $soql = "SELECT Id, FirstName, LastName, Email, CreatedDate
                 FROM Contact
                 ORDER BY CreatedDate DESC
                 LIMIT {$limit}";
        return $this->provider->query($soql);
    }

    /** @return array{ok:bool, id:string, status:int, raw:mixed, error?:string} */
    public function updateContactDescription(string $id, string $description): array
    {
        return $this->provider->updateContact($id, ['Description' => $description]);
    }

    /**
     * Create a completed call Task tied to a Contact (simple).
     * @return array{ok:bool, id?:string, status:int, raw:mixed, error?:string}
     */
    public function logCompletedCall(string $contactId, string $subject = 'Marcus call', ?string $description = null): array
    {
        $payload = [
            'subject' => $subject,
            'status'  => 'Completed',
        ];
        if ($description !== null && $description !== '') {
            $payload['description'] = $description;
        }
        return $this->provider->createTaskOrCallLog($contactId, $payload);
    }

    /**
     * Flexible call logger with optional fields (subtype, type, disposition, duration, date).
     * @param string $contactId
     * @param array  $opts See docs/CRM_LAYER.md for keys
     * @return array{ok:bool, id?:string, status:int, raw:mixed, error?:string}
     */
    public function logCall(string $contactId, array $opts = []): array
    {
        $payload = [
            'subject'               => $opts['subject'] ?? 'Marcus call',
            'status'                => $opts['status']  ?? 'Completed',
        ];

        foreach (['description','task_subtype','call_type','call_disposition','activity_date'] as $k) {
            if (array_key_exists($k, $opts) && $opts[$k] !== null && $opts[$k] !== '') {
                $payload[$k] = $opts[$k];
            }
        }
        if (array_key_exists('call_duration_seconds', $opts)) {
            $payload['call_duration_seconds'] = (int)$opts['call_duration_seconds'];
        }

        return $this->provider->createTaskOrCallLog($contactId, $payload);
    }
}
