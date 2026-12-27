<?php

namespace Tests\Support;

use App\Models\Service;
use Modules\Servers\Custom\CustomModule;

/** A server module that may refuse a package change, and warns what dropping an option loses. */
class PlanChangeTestModule extends CustomModule
{
    public static bool $refuse = false;

    public function getModuleName(): string
    {
        return 'planchangetest';
    }

    public function changePackage(Service $service, array $newPackage): array
    {
        return self::$refuse
            ? ['success' => false, 'message' => 'The account uses more space than the smaller plan has.']
            : ['success' => true];
    }

    public function optionRemovalWarnings(Service $service): array
    {
        return ['Dropping the remote copy deletes the copies kept so far.', '', ['not a line']];
    }
}
