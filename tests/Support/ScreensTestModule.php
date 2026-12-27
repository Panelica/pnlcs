<?php

namespace Tests\Support;

use App\Models\Service;
use Illuminate\Support\HtmlString;
use Modules\Servers\Custom\CustomModule;
use RuntimeException;

class ScreensTestModule extends CustomModule
{
    public static bool $throw = false;

    public static bool $refuseRenew = false;

    public static array $ran = [];

    public function getModuleName(): string
    {
        return 'screenstest';
    }

    public function clientAreaPanel(Service $service): HtmlString
    {
        if (self::$throw) {
            throw new RuntimeException('drawing failed');
        }

        return new HtmlString('<div id="screens-client">client section for #'.$service->id.'</div>');
    }

    public function adminAreaPanel(Service $service): HtmlString
    {
        return new HtmlString('<div id="screens-admin">staff section</div>');
    }

    public function customFunctions(): array
    {
        return ['staffOnly' => 'Staff only', 'both' => 'Both sides'];
    }

    public function clientFunctions(): array
    {
        return ['both' => 'Both sides'];
    }

    public function servicePageHides(): array
    {
        return ['server_details', 'change_password'];
    }

    public function isProvisioned(Service $service): bool
    {
        return (bool) ($service->module_data['done'] ?? false);
    }

    public function emailMergeFields(Service $service): array
    {
        return ['service_extra' => 'extra value', 'service_product' => 'must not win'];
    }

    public function staffOnly(Service $service): array
    {
        self::$ran[] = 'staffOnly';

        return ['success' => true, 'message' => 'staff function ran'];
    }

    public function both(Service $service): array
    {
        self::$ran[] = 'both';

        return ['success' => true, 'message' => 'shared function ran'];
    }

    public function renew(Service $service): array
    {
        self::$ran[] = 'renew';

        return self::$refuseRenew ? ['success' => false, 'message' => 'vendor balance too low'] : ['success' => true, 'message' => 'renewed'];
    }
}
