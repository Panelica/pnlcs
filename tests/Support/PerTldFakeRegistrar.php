<?php

namespace Tests\Support;

use Modules\Registrars\OpenProvider\OpenProviderRegistrar;

/** A registrar that remembers which names it was asked about; those starting with "free" are available. */
class PerTldFakeRegistrar extends OpenProviderRegistrar
{
    public static array $asked = [];

    public function __construct() {}

    public function checkAvailability(string $domain): array
    {
        self::$asked[] = $domain;

        return ['available' => str_starts_with($domain, 'free'), 'domain' => $domain];
    }
}
