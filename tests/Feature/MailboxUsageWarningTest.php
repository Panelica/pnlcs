<?php

use App\Mail\MailboxUsageWarningMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\EmailTemplate;
use App\Models\Product;
use App\Models\ProductGroup;
use App\Models\Server;
use App\Models\Service;
use App\Models\ServiceMailbox;
use App\Models\Setting;
use App\Services\MailboxUsageWarningService;
use Database\Seeders\EmailTemplateSeeder;
use Illuminate\Http\Client\Request;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Modules\Servers\Plesk\PleskModule;

/*
 * The warning about mailboxes that are nearly full: read once a day from the
 * server of each service, told to the customer once per crossing.
 */

const MUW_GB = 1073741824;

/** A share of a gigabyte in bytes, rounded up so 0.8 is 80% and not 79.99%. */
function muwShare(float $gigabytes): int
{
    return (int) ceil($gigabytes * MUW_GB);
}

function muwService(string $domain = 'example.test'): Service
{
    $server = Server::factory()->create([
        'type' => 'plesk', 'hostname' => 'plesk-mailboxes.test', 'ip_address' => '', 'port' => 8443,
        'username' => 'admin', 'access_hash' => 'PLESK-KEY', 'active' => true,
    ]);
    $service = Service::factory()->create([
        'client_id' => Client::factory()->create(['email' => 'owner@customer.test', 'first_name' => 'Ada'])->id,
        'product_id' => Product::factory()->create(['name' => 'Hosting Base', 'group_id' => ProductGroup::factory()->create()->id])->id,
        'server_id' => $server->id, 'status' => 'active', 'domain' => $domain,
    ]);
    $service->forceFill(['module_data' => ['plesk_domain_id' => '109']])->save();

    return $service->fresh();
}

/** @param  list<array{0: string, 1: int, 2: int, 3?: bool}>  $mailboxes name, quota, usage, enabled */
function muwMailXml(array $mailboxes): string
{
    $results = '';
    foreach ($mailboxes as $mailbox) {
        $enabled = ($mailbox[3] ?? true) ? 'true' : 'false';
        $results .= "<result><status>ok</status><mailname><id>1</id><name>{$mailbox[0]}</name>"
            ."<mailbox><enabled>{$enabled}</enabled><quota>{$mailbox[1]}</quota><usage>{$mailbox[2]}</usage></mailbox></mailname></result>";
    }

    return '<get_info>'.($results ?: '<result><status>ok</status></result>').'</get_info>';
}

/**
 * Plesk answering for subscription 109: its main domain and, when given, one
 * added domain (site 110). $state is read at every call, so a test changes
 * what the server reports between two runs.
 *
 * @param  array{main: list<array>, added?: list<array>, default?: int, down?: bool}  $state
 */
function muwFakePlesk(array &$state): void
{
    Http::fake(function (Request $request) use (&$state) {
        if ($state['down'] ?? false) {
            return Http::response('', 500);
        }

        if (str_contains($request->body(), '<webspace>')) {
            $default = $state['default'] ?? -1;
            $site = isset($state['added'])
                ? '<result><status>ok</status><id>110</id><data><gen_info><name>added.test</name></gen_info></data></result>'
                : '<result><status>ok</status></result>';

            return Http::response('<packet><webspace><get><result><status>ok</status><id>109</id><data>'
                .'<gen_info><name>example.test</name></gen_info>'
                ."<limits><limit><name>mbox_quota</name><value>{$default}</value></limit></limits>"
                ."</data></result></get></webspace><site><get>{$site}</get></site></packet>");
        }

        return Http::response('<packet><mail>'.muwMailXml($state['main'])
            .(isset($state['added']) ? muwMailXml($state['added']) : '').'</mail></packet>');
    });
}

beforeEach(function () {
    Setting::set(MailboxUsageWarningService::SETTING, '80');
});

test('Plesk reports the mailboxes of the main and the added domains with their limits', function () {
    $state = [
        'default' => 2 * MUW_GB,
        'main' => [['info', 5 * MUW_GB, 1000], ['sales', -1, 2000], ['closed', MUW_GB, 3000, false]],
        'added' => [['office', MUW_GB, 4000]],
    ];
    muwFakePlesk($state);

    expect((new PleskModule)->mailboxUsage(muwService()))->toBe([
        ['address' => 'info@example.test', 'used' => 1000, 'limit' => 5 * MUW_GB],
        ['address' => 'sales@example.test', 'used' => 2000, 'limit' => 2 * MUW_GB],
        ['address' => 'office@added.test', 'used' => 4000, 'limit' => MUW_GB],
    ]);
});

test('a Plesk mailbox of the default size has no limit when the subscription has none', function () {
    $state = ['default' => -1, 'main' => [['info', -1, 1000]]];
    muwFakePlesk($state);

    expect((new PleskModule)->mailboxUsage(muwService()))->toBe([
        ['address' => 'info@example.test', 'used' => 1000, 'limit' => 0],
    ]);
});

test('Plesk gives no mailbox list when the server does not answer', function () {
    $state = ['down' => true, 'main' => []];
    muwFakePlesk($state);

    expect((new PleskModule)->mailboxUsage(muwService()))->toBeNull();
});

test('the customer gets one email listing the mailboxes over the threshold, fullest first', function () {
    Mail::fake();
    $state = ['main' => [
        ['half', MUW_GB, muwShare(0.5)],
        ['edge', MUW_GB, muwShare(0.8)],
        ['full', MUW_GB, muwShare(0.97)],
        ['nolimit', -1, 50 * MUW_GB],
    ]];
    muwFakePlesk($state);
    $service = muwService();

    $report = app(MailboxUsageWarningService::class)->run();

    expect($report['services'])->toBe(1)->and($report['warned'])->toHaveCount(1);
    Mail::assertQueued(MailboxUsageWarningMail::class, 1);
    Mail::assertQueued(MailboxUsageWarningMail::class, fn (MailboxUsageWarningMail $mail) => $mail->hasTo('owner@customer.test')
        && array_column($mail->mailboxes, 'address') === ['full@example.test', 'edge@example.test']
        && array_column($mail->mailboxes, 'percent') === [97, 80]);
    expect(ServiceMailbox::where('service_id', $service->id)->count())->toBe(4)
        ->and(ServiceMailbox::whereNotNull('warning_sent_at')->pluck('address')->sort()->values()->all())
        ->toBe(['edge@example.test', 'full@example.test']);
});

test('a mailbox is told once, and again only after it dropped under the threshold by the margin', function () {
    Mail::fake();
    $state = ['main' => [['info', MUW_GB, muwShare(0.9)]]];
    muwFakePlesk($state);
    muwService();
    $warnings = app(MailboxUsageWarningService::class);

    $warnings->run();
    $warnings->run();
    Mail::assertQueued(MailboxUsageWarningMail::class, 1);

    // 78%: under the threshold, inside the margin. Back to 90%: still told.
    $state['main'] = [['info', MUW_GB, muwShare(0.78)]];
    $warnings->run();
    $state['main'] = [['info', MUW_GB, muwShare(0.9)]];
    $warnings->run();
    Mail::assertQueued(MailboxUsageWarningMail::class, 1);

    // 70%: emptied. The next crossing is a new one.
    $state['main'] = [['info', MUW_GB, muwShare(0.7)]];
    $warnings->run();
    $state['main'] = [['info', MUW_GB, muwShare(0.9)]];
    $warnings->run();
    Mail::assertQueued(MailboxUsageWarningMail::class, 2);
});

test('a second mailbox crossing later is told on its own', function () {
    Mail::fake();
    $state = ['main' => [['first', MUW_GB, muwShare(0.9)], ['second', MUW_GB, 1000]]];
    muwFakePlesk($state);
    muwService();
    $warnings = app(MailboxUsageWarningService::class);
    $warnings->run();

    $state['main'][1] = ['second', MUW_GB, muwShare(0.85)];
    $warnings->run();

    Mail::assertQueued(MailboxUsageWarningMail::class, 2);
    Mail::assertQueued(MailboxUsageWarningMail::class, fn (MailboxUsageWarningMail $mail) => array_column($mail->mailboxes, 'address') === ['second@example.test']);
});

test('while the setting is off no server is asked and nobody is warned', function () {
    Mail::fake();
    Setting::set(MailboxUsageWarningService::SETTING, '0');
    $state = ['main' => [['info', MUW_GB, MUW_GB]]];
    muwFakePlesk($state);
    muwService();

    $this->artisan('pnlcs:mailbox-usage')->expectsOutputToContain('is off')->assertSuccessful();

    Http::assertNothingSent();
    Mail::assertNothingQueued();
    expect(ServiceMailbox::count())->toBe(0);
});

test('a server that does not answer leaves what is known untouched', function () {
    Mail::fake();
    $state = ['main' => [['info', MUW_GB, muwShare(0.9)]]];
    muwFakePlesk($state);
    muwService();
    $warnings = app(MailboxUsageWarningService::class);
    $warnings->run();

    $state['down'] = true;
    $report = $warnings->run();

    expect($report['unanswered'])->toBe(1)->and($report['services'])->toBe(0);
    expect(ServiceMailbox::whereNotNull('warning_sent_at')->pluck('address')->all())->toBe(['info@example.test']);
    Mail::assertQueued(MailboxUsageWarningMail::class, 1);
});

test('a mailbox the server no longer has is forgotten', function () {
    Mail::fake();
    $state = ['main' => [['info', MUW_GB, 1000], ['old', MUW_GB, 1000]]];
    muwFakePlesk($state);
    muwService();
    $warnings = app(MailboxUsageWarningService::class);
    $warnings->run();

    $state['main'] = [['info', MUW_GB, 1000]];
    $warnings->run();

    expect(ServiceMailbox::pluck('address')->all())->toBe(['info@example.test']);
});

test('services that are not active are not read', function () {
    Mail::fake();
    $state = ['main' => [['info', MUW_GB, MUW_GB]]];
    muwFakePlesk($state);
    muwService()->update(['status' => 'suspended']);

    app(MailboxUsageWarningService::class)->run();

    Http::assertNothingSent();
    Mail::assertNothingQueued();
});

test('a dry run lists what would be sent and neither stores nor sends', function () {
    Mail::fake();
    $state = ['main' => [['info', MUW_GB, muwShare(0.9)]]];
    muwFakePlesk($state);
    muwService();

    $this->artisan('pnlcs:mailbox-usage --dry-run')
        ->expectsOutputToContain('info@example.test 90%')
        ->expectsOutputToContain('would warn 1 customer(s)')
        ->assertSuccessful();

    Mail::assertNothingQueued();
    expect(ServiceMailbox::count())->toBe(0);
});

test('a reworded template gets one line per mailbox', function () {
    (new EmailTemplateSeeder)->run();
    EmailTemplate::where('name', 'Mailbox Usage Warning')->where('language', 'en')->update(['custom' => true]);
    $sent = [];
    Event::listen(MessageSent::class, function (MessageSent $event) use (&$sent) {
        $sent[] = $event->message;
    });
    $state = ['main' => [['info', 2 * MUW_GB, muwShare(1.9)]]];
    muwFakePlesk($state);
    muwService();

    app(MailboxUsageWarningService::class)->run();

    expect($sent)->toHaveCount(1);
    expect($sent[0]->getSubject())->toContain('Mailboxes almost full on example.test');
    expect($sent[0]->getHtmlBody())->toContain('info@example.test: 1.9 GB / 2 GB (95%)')
        ->toContain('Hosting Base')
        ->not->toContain('{mailbox_list}');
});

test('without the template the built-in email lists the mailboxes in a table', function () {
    EmailTemplate::where('name', 'Mailbox Usage Warning')->delete();
    $service = muwService();
    $mailbox = new ServiceMailbox(['service_id' => $service->id, 'address' => 'info@example.test', 'used' => 900 * 1048576, 'limit' => MUW_GB]);

    $html = (new MailboxUsageWarningMail($service, collect([$mailbox])))->render();

    expect($html)->toContain('info@example.test')->toContain('900 MB')->toContain('1 GB')->toContain('87%');
});

test('staff set the threshold in the general settings, from the offered values only', function () {
    $admin = Admin::factory()->create(['role_id' => AdminRole::factory()->fullAdmin()->create()->id]);

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['MailboxUsageWarningPercent' => '90'])
        ->assertSessionHasNoErrors();
    expect((int) Setting::get(MailboxUsageWarningService::SETTING))->toBe(90);

    $this->actingAs($admin, 'admin')->post(route('admin.settings.general.update'), ['MailboxUsageWarningPercent' => '150'])
        ->assertSessionHasErrors('MailboxUsageWarningPercent');
    expect((int) Setting::get(MailboxUsageWarningService::SETTING))->toBe(90);
});
