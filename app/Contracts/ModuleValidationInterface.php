<?php

declare(strict_types=1);

namespace App\Contracts;

/**
 * Optional cross-field validation for a module configuration.
 *
 * The schema engine validates one field at a time. A module that needs rules
 * across fields (a maximum that must exceed a minimum, an address range, a
 * date window) implements this interface; the platform calls it after the
 * schema rules and reports the first message on the form.
 */
interface ModuleValidationInterface
{
    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $existing
     * @return array<string, string> field => error message
     */
    public function validateConfig(string $scope, array $values, array $existing = []): array;
}
