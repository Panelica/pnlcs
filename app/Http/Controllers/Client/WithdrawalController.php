<?php

namespace App\Http\Controllers\Client;

use App\Enums\OrderStatus;
use App\Http\Controllers\Concerns\ResolvesClient;
use App\Http\Controllers\Controller;
use App\Mail\OrderWithdrawalReceivedMail;
use App\Models\Client;
use App\Models\Order;
use App\Models\Setting;
use App\Models\TicketDepartment;
use App\Services\TicketService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

/**
 * The online withdrawal function the EU requires for distance contracts
 * concluded from 19 June 2026 (Directive (EU) 2023/2673, article 11a of the
 * Consumer Rights Directive). With OnlineWithdrawal on, for 14 days from an
 * order a private customer finds "withdraw from the contract here" in the
 * client area, confirms it in a second step, and gets an email at once
 * saying when it was received. It does not end a service or refund anything
 * by itself: it opens a ticket, and staff act on it.
 */
class WithdrawalController extends Controller
{
    use ResolvesClient;

    public const DAYS = 14;

    /**
     * The orders the current customer can still withdraw from: a private
     * customer's, placed in the last 14 days, not cancelled, not withdrawn.
     * None while OnlineWithdrawal is off.
     *
     * @return Collection<int, Order>
     */
    public function openOrders(): Collection
    {
        return self::openFor($this->currentClient());
    }

    /** @return Collection<int, Order> */
    public static function openFor(?Client $client): Collection
    {
        if (Setting::get('OnlineWithdrawal', '0') !== '1' || ! $client || $client->client_type !== 'individual') {
            return collect();
        }

        return Order::where('client_id', $client->id)
            // The 14 days run from the order confirmation, mailed as the
            // order is placed; the last one counts in full, to midnight.
            ->where('created_at', '>=', now()->subDays(self::DAYS)->startOfDay())
            ->whereNull('withdrawal_requested_at')
            ->whereNotIn('status', [OrderStatus::Cancelled->value, OrderStatus::Fraud->value])
            ->orderByDesc('id')
            ->get();
    }

    public function show(Order $order): View
    {
        $this->authorizeOpen($order);

        return view('client.withdrawal.show', [
            'order' => $order->load('services.product', 'domains'),
            'until' => $order->created_at->copy()->addDays(self::DAYS),
        ]);
    }

    public function store(Order $order, TicketService $tickets): RedirectResponse
    {
        $this->authorizeOpen($order);
        $client = $order->client;
        $at = now();

        $ticket = $tickets->createTicket([
            'department_id' => TicketDepartment::orderBy('id')->value('id'),
            'client_id' => $client->id,
            'name' => trim($client->first_name.' '.$client->last_name),
            'email' => $client->email,
            'title' => __('client.withdrawal.ticket_title', ['order' => $order->order_num], $client->language),
            'message' => __('client.withdrawal.ticket_message', [
                'order' => $order->order_num,
                'date' => $at->format(date_fmt()), 'time' => $at->format('H:i'),
                'ip' => request()->ip(),
            ], $client->language),
            'priority' => 'high',
        ]);

        $order->update(['withdrawal_requested_at' => $at, 'withdrawal_ip' => request()->ip(), 'withdrawal_ticket_id' => $ticket->id]);

        Mail::to($client->email)->send(new OrderWithdrawalReceivedMail($order->fresh()));

        return redirect()->route('client.home')->with('success', __('client.withdrawal.received', [
            'order' => $order->order_num, 'date' => $at->format(date_fmt()), 'time' => $at->format('H:i'),
        ]));
    }

    private function authorizeOpen(Order $order): void
    {
        abort_unless(self::openFor($this->currentClient())->contains('id', $order->id), 404);
    }
}
