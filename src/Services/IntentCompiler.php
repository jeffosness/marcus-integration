<?php declare(strict_types=1);
namespace App\Services;

final class IntentCompiler {
  public function __construct(private string $provider = 'salesforce') {}
  public function compile(array $intent): array {
    if (!\function_exists('compile_intent_to_provider_query')) {
      require_once __DIR__ . '/../intent_compile.php';
    }
    return \compile_intent_to_provider_query($intent, $this->provider);
  }
}
