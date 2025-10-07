<?php declare(strict_types=1);
namespace App\Services;

final class SearchService {
  public function __construct(private IntentCompiler $compiler, private SalesforceClient $sf) {}
  public function handle(array $intent): array {
    $compiled = $this->compiler->compile($intent);
    // Prefer SOQL path if available
    try {
      $result = $this->sf->querySOQL($compiled['soql']);
    } catch (\Throwable) {
      // fallback to structured query if needed
      $result = $this->sf->queryObjectRecords(
        \ucfirst($compiled['object']),
        $compiled['select'],
        null, null,
        $compiled['limit'] ?? 50,
        0
      );
    }
    return ['compiled' => $compiled, 'result' => $result];
  }
}
