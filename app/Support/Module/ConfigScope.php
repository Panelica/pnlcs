<?php

declare(strict_types=1);

namespace App\Support\Module;

use InvalidArgumentException;

/**
 * The owner of a configuration bag.
 *
 * A scope decides where values are stored and whether ordinary (non-credential)
 * secrets are allowed. Server and product configuration must use credentials
 * for secrets; the other scopes keep support for legacy password fields.
 */
enum ConfigScope: string
{
    case Server = 'server';
    case Product = 'product';
    case Gateway = 'gateway';
    case Registrar = 'registrar';
    case Ssl = 'ssl';
    case Addon = 'addon';
    case Service = 'service';
    case Global = 'global';

    /**
     * Whether a schema of this scope may declare password/secret fields.
     *
     * Server, product and service configuration must declare secrets through
     * credentialRequirement() so they can never land in a plain JSON column.
     */
    public function allowsSecrets(): bool
    {
        return match ($this) {
            self::Server, self::Product, self::Service => false,
            default => true,
        };
    }

    public static function fromString(string $scope): self
    {
        $scope = strtolower(trim($scope));

        foreach (self::cases() as $case) {
            if ($case->value === $scope) {
                return $case;
            }
        }

        throw new InvalidArgumentException("Unknown module config scope [{$scope}].");
    }
}
