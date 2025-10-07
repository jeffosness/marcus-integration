<?php declare(strict_types=1);
namespace App\Services;

final class SalesforceClient {
  public function __construct(private string $userRef, private ?string $apiVersion = null) {}

  private function tokens(): array {
    require_once __DIR__ . '/../mcp/provider_factory_read.php';
    $ver = $this->apiVersion ?? 'v61.0';

    if (class_exists('\ProviderFactoryRead')) {
      if (method_exists('\ProviderFactoryRead', 'forSalesforce')) {
        $p = \ProviderFactoryRead::forSalesforce(userRef: $this->userRef, apiVersion: $ver);
        return ['provider' => $p];
      }
      if (method_exists('\ProviderFactoryRead', 'for')) {
        $p = \ProviderFactoryRead::for('salesforce', $this->userRef, $ver);
        return ['provider' => $p];
      }
      if (method_exists('\ProviderFactoryRead', 'salesforce')) {
        $p = \ProviderFactoryRead::salesforce($this->userRef, $ver);
        return ['provider' => $p];
      }
    }
    if (function_exists('\provider_factory_for_salesforce')) {
      $p = \provider_factory_for_salesforce($this->userRef, $ver);
      return ['provider' => $p];
    }
    if (function_exists('\provider_factory_read')) {
      $p = \provider_factory_read('salesforce', $this->userRef, $ver);
      return ['provider' => $p];
    }
    throw new \RuntimeException('No readable Salesforce provider factory found (expected ProviderFactoryRead::forSalesforce/for/salesforce or function fallback).');
  }

  public function describeObjectFields(string $object): array {
    $p = $this->tokens()['provider'];
    if (!\method_exists($p, 'describeObjectFields')) {
      throw new \RuntimeException('describeObjectFields not implemented');
    }
    return $p->describeObjectFields($this->userRef, $object);
  }

  public function querySOQL(string $soql): array {
    $p = $this->tokens()['provider'];
    if (!\method_exists($p, 'querySOQL')) {
      throw new \RuntimeException('querySOQL not implemented');
    }
    return $p->querySOQL($this->userRef, $soql);
  }

  public function queryObjectRecords(
    string $object, array $select, ?array $filters, ?array $orderBy, int $limit, int $offset
  ): array {
    $p = $this->tokens()['provider'];
    if (!\method_exists($p, 'queryObjectRecords')) {
      throw new \RuntimeException('queryObjectRecords not implemented');
    }
    return $p->queryObjectRecords($this->userRef, $object, $select, $filters, $orderBy, $limit, $offset);
  }
}
