<?php

namespace App\Contracts;

/**
 * @deprecated since 1.37: declare the methods in ModuleManifest::optionSources
 *             instead. This interface stays as an adapter in 1.x and is removed
 *             in 2.0.
 *
 * Optional declaration of the methods a module exposes as `options_source`.
 *
 * The platform refuses to call a method that is not listed here, so a typo in
 * a schema cannot reach an unrelated public method. A listed method must be
 * public, non-static and take no required arguments; the resolver checks that
 * before calling it and fails closed.
 */
interface ModuleOptionSourceInterface
{
    /**
     * @return list<string> method names, e.g. ['listPlans']
     */
    public function optionSources(): array;
}
