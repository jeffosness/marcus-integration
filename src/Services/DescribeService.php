<?php declare(strict_types=1);
namespace App\Services;

final class DescribeService {
  public function __construct(private SalesforceClient $sf) {}
  public function handle(string $object): array {
    return $this->sf->describeObjectFields($object);
  }
}
