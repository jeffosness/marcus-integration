<?php
declare(strict_types=1);

interface CRMReadProviderInterface
{
    public function getAuthStatus(string $userRef): AuthStatus;
    public function searchContacts(string $userRef, SearchQuery $query): array;
    public function getContactById(string $userRef, string $id): ContactFull;

    // Schema discovery
    public function listObjects(string $userRef): array;
    public function describeObjectFields(string $userRef, string $object): array;
    public function searchObjectFields(string $userRef, string $object, string $q): array;

    // NEW: generic querying on any field (read-only)
    public function queryObjectRecords(
      string $userRef,
      string $object,
      ?array $select,
      array $where,
      ?array $orderBy,
      int $limit,
      int $offset
    ): array;
}
