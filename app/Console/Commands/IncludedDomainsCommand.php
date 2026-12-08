<?php

namespace App\Console\Commands;

use App\Enums\ServiceStatus;
use App\Models\Domain;
use App\Models\DomainPricing;
use App\Models\Service;
use App\Services\DomainService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Domains that renew free with a product (Product::renewsFreeDomain): the
 * renewal stays free while that service is active on a cycle the product
 * gives the domain on, and from the next renewal on is charged at the list
 * price once it is not.
 *
 * A domain at no charge never reaches a renewal invoice, and a domain renews
 * at the registrar only through one. So this renews the included ones at the
 * registrar itself, some days before they are due, and gives the others back
 * their price early enough for the renewal reminders and invoice to carry it.
 * Runs daily before the invoice run.
 */
class IncludedDomainsCommand extends Command
{
    protected $signature = 'pnlcs:included-domains
        {--dry-run : Show what would happen; change nothing}';

    protected $description = 'Renew the domains a product renews free, or charge them once the product no longer does';

    /** How far ahead a domain that is no longer included gets its price back: past the next renewal reminder and invoice. */
    private const REPRICE_MONTHS = 3;

    /** How many days before it is due an included domain is renewed at the registrar. */
    private const RENEW_DAYS = 14;

    public function handle(DomainService $domains): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $renewBy = now()->addDays(self::RENEW_DAYS)->endOfDay();
        $repriceBy = now()->addMonthsNoOverflow(self::REPRICE_MONTHS)->endOfMonth();

        $this->renewable()
            ->where('next_due_date', '<=', $repriceBy)
            ->with('includedWith.product')
            ->orderBy('next_due_date')
            ->each(function (Domain $domain) use ($domains, $dryRun, $renewBy) {
                if (! self::stillIncluded($domain, $domain->includedWith)) {
                    $price = self::listPrice($domain);
                    if ($price === null) {
                        $this->warn("{$domain->domain}: no longer renews free, but its extension has no renewal price; left free.");

                        return;
                    }
                    $this->line("{$domain->domain}: no longer renews free, renewal at the list price {$price}");
                    if (! $dryRun) {
                        $domain->update(['recurring_amount' => $price, 'included_with_service_id' => null]);
                    }

                    return;
                }

                if (Carbon::parse($domain->next_due_date)->lte($renewBy)) {
                    $this->line("{$domain->domain}: included, renewed at the registrar");
                    if (! $dryRun) {
                        $domains->renewDomain($domain, max(1, (int) $domain->registration_period));
                    }
                }
            });

        return self::SUCCESS;
    }

    /**
     * Included domains that renew: active or in grace, not switched off by the customer, at no charge.
     *
     * @return Builder<Domain>
     */
    private function renewable(): Builder
    {
        return Domain::query()
            ->whereNotNull('included_with_service_id')
            ->whereIn('status', ['active', 'grace'])
            ->where(fn ($q) => $q->whereNull('payment_method')->orWhere('payment_method', '!=', 'none'))
            ->whereNotNull('next_due_date')
            ->where('recurring_amount', '<=', 0);
    }

    /**
     * Whether the service still renews the domain free: active (or suspended,
     * still under contract), its product still renewing this extension free,
     * on the cycle the service is billed on.
     */
    public static function stillIncluded(Domain $domain, ?Service $service): bool
    {
        if ($service === null || ! in_array(strtolower((string) $service->status), [ServiceStatus::Active->value, ServiceStatus::Suspended->value, ServiceStatus::Pending->value], true)) {
            return false;
        }

        return (bool) $service->product?->renewsFreeDomain(self::extensionOf($domain), str_replace(['-', ' ', '_'], '', (string) $service->billing_cycle));
    }

    /** What the renewal costs at the list price: the extension's renewal, and the privacy it carries, for its term. */
    public static function listPrice(Domain $domain): ?float
    {
        $pricing = DomainPricing::where('extension', self::extensionOf($domain))->first();
        if (! $pricing || (float) $pricing->renew_price <= 0) {
            return null;
        }

        $years = max(1, (int) $domain->registration_period);
        $privacy = $domain->id_protection ? (float) $pricing->privacy_price : 0.0;

        return round(((float) $pricing->renew_price + $privacy) * $years, 2);
    }

    /** The domain's extension, lowercased: a name stored as "Shop.COM" is a .com like any other. */
    private static function extensionOf(Domain $domain): string
    {
        return '.'.implode('.', array_slice(explode('.', strtolower((string) $domain->domain)), 1));
    }
}
