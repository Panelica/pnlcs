<?php

namespace Tests\Support;

use Modules\Registrars\HRD\HrdClient;

/** An HRD client whose domain/info and privacySet are recorded instead of sent. */
class PrivacyHrdClient extends HrdClient
{
    public ?string $lastName = null;

    public ?bool $lastPrivacy = null;

    public function __construct(private string $privacy = 'false')
    {
        parent::__construct('login', 'pass', '00');
    }

    public function domainInfo(string $domain): array
    {
        return ['name' => $domain, 'status' => 'registered', 'exDate' => '2027-01-01', 'privacy' => $this->privacy];
    }

    public function domainPrivacySet(string $domain, bool $privacy): void
    {
        $this->lastName = $domain;
        $this->lastPrivacy = $privacy;
    }
}
