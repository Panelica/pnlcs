<?php

use App\Providers\ModuleServiceProvider;
use App\Services\Module\ModuleRegistry;
use Illuminate\Support\Facades\File;

/*
 * A mailbox transport (the Gmail API, say) is not a server module: it
 * provisions nothing. Manifest type "mail" lets one install as what it is -
 * its class is the shipped MailboxClientInterface - instead of disguising
 * itself as "server" to get discovered, where it pollutes server pickers and
 * must refuse every provisioning call.
 */

function mailTypeDirs(): array
{
    return [base_path('modules/Mail/ZzMailTransport'), base_path('modules/Mail/ZzMailFake')];
}

afterEach(function () {
    foreach (mailTypeDirs() as $dir) {
        File::deleteDirectory($dir);
    }
    app()->forgetInstance(ModuleRegistry::class);
    (new ModuleServiceProvider(app()))->register();
});

test('a manifest typed mail registers as a mail module and not as a server module', function () {
    $dir = base_path('modules/Mail/ZzMailTransport');
    File::ensureDirectoryExists($dir);
    File::put("{$dir}/ZzMailTransport.php", <<<'PHP'
<?php

namespace Modules\Mail\ZzMailTransport;

use App\Contracts\MailboxClientInterface;
use App\Models\TicketDepartment;

class ZzMailTransport implements MailboxClientInterface
{
    public function fetchMessages(TicketDepartment $department, int $limit = 25): array
    {
        return [];
    }

    public function markProcessed(TicketDepartment $department, string $uid): void {}

    public function disconnect(): void {}
}
PHP);
    File::put("{$dir}/pnlcs.json", json_encode([
        'name' => 'ZzMailTransport',
        'type' => 'mail',
        'class' => 'Modules\\Mail\\ZzMailTransport\\ZzMailTransport',
    ]));

    app()->forgetInstance(ModuleRegistry::class);
    (new ModuleServiceProvider(app()))->register();
    $registry = app(ModuleRegistry::class);

    expect($registry->getMailModules())->toContain('zzmailtransport')
        ->and($registry->isDiscovered('mail', 'zzmailtransport'))->toBeTrue()
        // The disguise problem: it must not appear among server modules.
        ->and($registry->getServerModules())->not->toContain('zzmailtransport')
        ->and($registry->has('server', 'zzmailtransport'))->toBeFalse();
});

test('a mail manifest naming a non-mailbox class is ignored', function () {
    $dir = base_path('modules/Mail/ZzMailFake');
    File::ensureDirectoryExists($dir);
    File::put("{$dir}/ZzMailFake.php", <<<'PHP'
<?php

namespace Modules\Mail\ZzMailFake;

class ZzMailFake
{
}
PHP);
    File::put("{$dir}/pnlcs.json", json_encode([
        'name' => 'ZzMailFake',
        'type' => 'mail',
        'class' => 'Modules\\Mail\\ZzMailFake\\ZzMailFake',
    ]));

    app()->forgetInstance(ModuleRegistry::class);
    (new ModuleServiceProvider(app()))->register();

    expect(app(ModuleRegistry::class)->has('mail', 'zzmailfake'))->toBeFalse();
});
