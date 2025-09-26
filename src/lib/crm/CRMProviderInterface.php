<?php declare(strict_types=1);

interface CRMProviderInterface
{
    /**
     * Run a read query (SOQL for Salesforce).
     * Returns a provider-agnostic array (we'll standardize shape in Step C-2).
     */
    public function query(string $soql): array;

    /**
     * Update a contact with provided fields.
     * Returns a provider-agnostic array (status, id/ids, raw payload).
     */
    public function updateContact(string $id, array $fields): array;

    /**
     * Create an activity log (Task / Call log).
     * Planned for Phase D; defined here so the API is stable.
     */
    public function createTaskOrCallLog(string $contactId, array $data): array;
}
