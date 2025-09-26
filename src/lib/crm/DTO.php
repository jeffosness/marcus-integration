<?php
declare(strict_types=1);

/**
 * Canonical DTOs (read-only) for ARKON's MCP CRM layer.
 * Standalone; does not replace Shapes.php.
 */

final class Phone implements JsonSerializable {
    public function __construct(
        public string $number,
        public ?string $label = null,
        public bool $primary = false,
    ) {}
    public function jsonSerialize(): array {
        return ['number'=>$this->number,'label'=>$this->label,'primary'=>$this->primary];
    }
}

final class Email implements JsonSerializable {
    public function __construct(
        public string $address,
        public ?string $label = null,
        public bool $primary = false,
    ) {}
    public function jsonSerialize(): array {
        return ['address'=>$this->address,'label'=>$this->label,'primary'=>$this->primary];
    }
}

final class Address implements JsonSerializable {
    public function __construct(
        public ?string $street = null,
        public ?string $city = null,
        public ?string $region = null,
        public ?string $postalCode = null,
        public ?string $country = null,
        public ?string $label = null
    ) {}
    public function jsonSerialize(): array {
        return [
            'street'=>$this->street,'city'=>$this->city,'region'=>$this->region,
            'postalCode'=>$this->postalCode,'country'=>$this->country,'label'=>$this->label
        ];
    }
}

final class OwnerRef implements JsonSerializable {
    public function __construct(
        public string $id,
        public ?string $name = null,
        public ?string $email = null
    ) {}
    public function jsonSerialize(): array {
        return ['id'=>$this->id,'name'=>$this->name,'email'=>$this->email];
    }
}

final class AuthStatus implements JsonSerializable {
    public function __construct(
        public string $provider,        // e.g., "salesforce"
        public bool $isConnected,
        public ?string $connectedAtIso = null,
        public ?string $userRef = null
    ) {}
    public function jsonSerialize(): array {
        return [
            'provider'=>$this->provider,
            'isConnected'=>$this->isConnected,
            'connectedAt'=>$this->connectedAtIso,
            'userRef'=>$this->userRef
        ];
    }
}

final class SearchQuery implements JsonSerializable {
    public function __construct(
        public ?string $q = null,
        public ?string $email = null,
        public ?string $phone = null,
        public int $limit = 25,
        public int $offset = 0
    ) {}
    public function jsonSerialize(): array {
        return [
            'q'=>$this->q,'email'=>$this->email,'phone'=>$this->phone,
            'limit'=>$this->limit,'offset'=>$this->offset
        ];
    }
}

final class ContactLite implements JsonSerializable {
    /**
     * @param Phone[] $phones
     * @param Email[] $emails
     */
    public function __construct(
        public string $id,
        public string $displayName,
        public array $phones = [],
        public array $emails = [],
        public string $provider = 'unknown'
    ) {}
    public function jsonSerialize(): array {
        return [
            'id'=>$this->id,'displayName'=>$this->displayName,
            'phones'=>$this->phones,'emails'=>$this->emails,'provider'=>$this->provider
        ];
    }
}

final class ContactFull implements JsonSerializable {
    /**
     * @param Phone[]   $phones
     * @param Email[]   $emails
     * @param Address[] $addresses
     */
    public function __construct(
        public string $id,
        public string $displayName,
        public ?string $firstName = null,
        public ?string $lastName = null,
        public array $phones = [],
        public array $emails = [],
        public array $addresses = [],
        public ?string $accountName = null,
        public ?OwnerRef $owner = null,
        public ?string $notes = null,
        public ?string $lastActivityAtIso = null,
        public ?string $createdAtIso = null,
        public ?string $updatedAtIso = null,
        public string $provider = 'unknown',
        public array $custom = []
    ) {}
    public function jsonSerialize(): array {
        return [
            'id'=>$this->id,'displayName'=>$this->displayName,
            'firstName'=>$this->firstName,'lastName'=>$this->lastName,
            'phones'=>$this->phones,'emails'=>$this->emails,'addresses'=>$this->addresses,
            'accountName'=>$this->accountName,'owner'=>$this->owner,'notes'=>$this->notes,
            'lastActivityAt'=>$this->lastActivityAtIso,
            'createdAt'=>$this->createdAtIso,'updatedAt'=>$this->updatedAtIso,
            'provider'=>$this->provider,'custom'=>$this->custom
        ];
    }
}

final class ErrorShape implements JsonSerializable {
    public function __construct(
        public string $code,            // e.g., "PROVIDER_UNAVAILABLE","NOT_FOUND","UNAUTHORIZED","RATE_LIMIT"
        public string $message,
        public ?string $provider = null,
        public ?string $correlationId = null
    ) {}
    public function jsonSerialize(): array {
        return [
            'code'=>$this->code,'message'=>$this->message,
            'provider'=>$this->provider,'correlationId'=>$this->correlationId
        ];
    }
}
