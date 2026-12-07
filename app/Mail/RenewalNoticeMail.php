<?php

namespace App\Mail;

use App\Mail\Concerns\LocalizesToRecipient;
use App\Models\Client;
use App\Models\Invoice;
use App\Services\InvoiceService;
use Carbon\Carbon;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * What the next billing day will invoice a customer for, sent ahead of it so
 * they can cancel what they no longer want (pnlcs:renewal-notice).
 */
class RenewalNoticeMail extends Mailable implements ShouldQueue
{
    use LocalizesToRecipient;
    use Queueable, SerializesModels;

    /**
     * @param  list<array{description: string, due: string, amount: float, domain?: bool, taxed?: bool}>  $lines
     * @param  string  $billingDay  Y-m-d, the day the invoice is raised
     */
    public function __construct(
        public Client $client,
        public array $lines,
        public string $billingDay,
    ) {
        $this->localizeTo($this->client);
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('email.renewal_notice.subject', [
            'account' => $this->accountName(),
            'date' => Carbon::parse($this->billingDay)->format(date_fmt()),
            'company' => company_name(),
        ]));
    }

    public function content(): Content
    {
        $billingDay = Carbon::parse($this->billingDay);
        $totals = $this->totals();

        return new Content(
            view: 'emails.renewal-notice',
            with: [
                'client' => $this->client,
                'accountName' => $this->accountName(),
                'lines' => $this->lines,
                'billingDate' => $billingDay->format(date_fmt()),
                'deadline' => $billingDay->copy()->subDay()->format(date_fmt()),
                'renewalList' => $this->plainList(),
                'subtotal' => $totals['subtotal'],
                'tax' => $totals['tax'],
                'taxRate' => $totals['tax_rate'],
                'total' => $totals['total'],
                'companyName' => company_name(),
            ],
        );
    }

    /**
     * Whose renewals these are: the company, or the person when there is none.
     * One address can receive the notices of several customers.
     */
    public function accountName(): string
    {
        return trim((string) $this->client->company_name) ?: trim($this->client->first_name.' '.$this->client->last_name);
    }

    /**
     * What the customer will be asked to pay: the tax the invoice will add is
     * counted here, so the notice and the invoice show the same total. No tax
     * is added for an exempt customer, a sale across the border that is not
     * charged the seller's tax, a shop that charges none, or prices that
     * already include it.
     *
     * @return array{subtotal: float, tax: float, tax_rate: float, total: float}
     */
    public function totals(): array
    {
        $subtotal = round(array_sum(array_column($this->lines, 'amount')), 2);

        if (Invoice::currentTaxMode() !== null) {
            return ['subtotal' => $subtotal, 'tax' => 0.0, 'tax_rate' => 0.0, 'total' => $subtotal];
        }

        $taxable = array_sum(array_column(array_filter($this->lines, fn (array $line) => $line['taxed'] ?? true), 'amount'));
        $tax = app(InvoiceService::class)->calculateTax((float) $taxable, $this->client->id);

        return [
            'subtotal' => $subtotal,
            'tax' => (float) $tax['tax'],
            'tax_rate' => (float) $tax['tax_rate'],
            'total' => round($subtotal + (float) $tax['tax'], 2),
        ];
    }

    /** A rate as it is read: 22, not 22.00; 8.5 stays 8.5. */
    public static function rateLabel(float $rate): string
    {
        return rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
    }

    /**
     * The lines as plain text, one per row, for a template written as text.
     * When tax is added, the amount before tax, the tax and the total follow.
     */
    private function plainList(): string
    {
        $rows = array_map(fn (array $line) => sprintf(
            '%s  %s  %s',
            $line['due'],
            empty($line['domain']) ? $line['description'] : __('email.renewal_notice.domain', ['domain' => $line['description']]),
            money_fmt($line['amount']),
        ), $this->lines);

        $totals = $this->totals();

        if ($totals['tax'] > 0) {
            $rows[] = '';
            $rows[] = __('email.renewal_notice.subtotal').'  '.money_fmt($totals['subtotal']);
            $rows[] = __('email.renewal_notice.tax', ['rate' => self::rateLabel($totals['tax_rate'])]).'  '.money_fmt($totals['tax']);
            $rows[] = __('email.renewal_notice.total_with_tax').'  '.money_fmt($totals['total']);
        }

        return implode("\n", $rows);
    }
}
