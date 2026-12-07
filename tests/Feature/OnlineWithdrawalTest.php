<?php

use App\Mail\OrderWithdrawalReceivedMail;
use App\Models\Client;
use App\Models\Order;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/*
 * The EU online withdrawal function (Directive (EU) 2023/2673, contracts from
 * 19 June 2026): "withdraw from the contract here", always in view for the
 * withdrawal period, a "confirm withdrawal" step, and an email at once with
 * the date and time it was received. It opens a ticket for staff; it does not
 * end or refund anything by itself. Behind OnlineWithdrawal, off by default.
 */

function withdrawingCustomer(string $type = 'individual', int $daysAgo = 3): array
{
    Setting::set('OnlineWithdrawal', '1');
    $user = User::factory()->create(['email_verified_at' => now()]);
    $client = Client::factory()->create(['client_type' => $type, 'language' => 'it']);
    $user->clients()->attach($client->id);
    $order = Order::factory()->create(['client_id' => $client->id, 'status' => 'active']);
    $order->forceFill(['created_at' => now()->subDays($daysAgo)])->save();
    TicketDepartment::factory()->create();

    return [$user, $order];
}

it('shows a private customer the withdrawal link for 14 days from the order', function () {
    [$user, $order] = withdrawingCustomer();
    app()->setLocale('it');

    $this->actingAs($user)->get(route('client.home'))->assertOk()
        ->assertSee('recedere dal contratto qui')
        ->assertSee(route('client.withdrawal.show', $order), false);

    $this->actingAs($user)->get(route('client.withdrawal.show', $order))->assertOk()->assertSee('Conferma recesso');
});

it('offers no withdrawal to a business or after 14 days', function (string $type, int $daysAgo) {
    [$user, $order] = withdrawingCustomer($type, $daysAgo);

    $this->actingAs($user)->get(route('client.home'))->assertOk()->assertDontSee(route('client.withdrawal.show', $order), false);
    $this->actingAs($user)->post(route('client.withdrawal.store', $order))->assertNotFound();
})->with([
    'business' => ['company', 3],
    'too late' => ['individual', 15],
]);

it('offers nothing while the setting is off', function () {
    [$user, $order] = withdrawingCustomer();
    Setting::set('OnlineWithdrawal', '0');

    $this->actingAs($user)->get(route('client.home'))->assertOk()->assertDontSee(route('client.withdrawal.show', $order), false);
    $this->actingAs($user)->post(route('client.withdrawal.store', $order))->assertNotFound();
});

it('counts the fourteenth day in full', function () {
    [$user, $order] = withdrawingCustomer();
    $order->forceFill(['created_at' => now()->subDays(14)->startOfDay()->addHours(10)])->save();
    $this->travelTo(now()->endOfDay()->subMinute());

    $this->actingAs($user)->get(route('client.withdrawal.show', $order))->assertOk();
});

it('records the withdrawal, opens a ticket and emails the customer at once', function () {
    Mail::fake();
    [$user, $order] = withdrawingCustomer();

    $this->actingAs($user)->post(route('client.withdrawal.store', $order))->assertRedirect(route('client.home'));

    $order->refresh();
    expect($order->withdrawal_requested_at)->not->toBeNull()
        ->and($order->status)->toBe('active')
        ->and(Ticket::find($order->withdrawal_ticket_id)?->client_id)->toBe($order->client_id);
    Mail::assertSent(OrderWithdrawalReceivedMail::class, fn ($mail) => $mail->hasTo($order->client->email) && $mail->order->is($order));

    // Once withdrawn, it is not offered again.
    $this->actingAs($user)->post(route('client.withdrawal.store', $order))->assertNotFound();
});

it('does not let a customer withdraw from someone else\'s order', function () {
    [, $order] = withdrawingCustomer();
    [$other] = withdrawingCustomer();

    $this->actingAs($other)->get(route('client.withdrawal.show', $order))->assertNotFound();
});
