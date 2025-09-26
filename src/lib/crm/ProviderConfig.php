<?php declare(strict_types=1);

final class ProviderConfig
{
    public string $key;        // 'salesforce', 'hubspot', etc.
    public string $tenantId;   // e.g. 00Dfn000006B849
    public string $apiVersion; // e.g. v61.0 (provider-specific)

    public function __construct(
        string $key,
        string $tenantId,
        string $apiVersion = 'v61.0'
    ) {
        $this->key        = strtolower(trim($key));
        $this->tenantId   = $tenantId;
        $this->apiVersion = $apiVersion;
    }

    public static function fromEnv(string $key = 'salesforce'): self
    {
        $tenant = getenv('ORG') ?: '00D_UNKNOWN_TENANT';
        // You could also make API version env-driven later if needed.
        return new self($key, $tenant, 'v61.0');
    }
}
