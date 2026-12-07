<?php

namespace App\Console\Commands;

use App\Models\Setting;
use App\Models\TaxRule;
use App\Services\EuVatRates;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class TaxRatesUpdateCommand extends Command
{
    protected $signature = 'pnlcs:tax-rates-update
        {--force : Run even when auto-update is disabled}
        {--dry-run : Show the differences without writing them}';

    protected $description = 'Update the standard VAT rate of the EU countries in the tax rules';

    public function handle(): int
    {
        if (! $this->option('force') && ! $this->option('dry-run') && Setting::get('TaxRatesAutoUpdate', '0') !== '1') {
            $this->info('Tax rates auto-update is disabled (setting TaxRatesAutoUpdate).');

            return self::SUCCESS;
        }

        $published = app(EuVatRates::class)->standardRates();
        if ($published === null) {
            Log::error('Tax rates update: every source failed');
            $this->error('No source of VAT rates answered - tax rules left as they are.');

            return self::FAILURE;
        }

        $write = ! $this->option('dry-run');
        $home = strtoupper(trim((string) Setting::get('Country', '')));
        $changed = [];
        $homeDiffers = null;

        foreach ($published['rates'] as $country => $rate) {
            $rule = TaxRule::where('country', $country)->where('state', '')
                ->orderByDesc('is_default')->orderBy('id')->first();
            $current = $rule ? (float) $rule->tax_rate : null;

            if ($current !== null && abs($current - $rate) < 0.00001) {
                continue;
            }

            // The shop's own rate is on every invoice it issues at home: a
            // difference there is told to staff, never written by a cron.
            if ($country === $home) {
                $homeDiffers = ['country' => $country, 'from' => $current, 'to' => $rate];
                $this->warn(sprintf('%s (the shop\'s country): rules say %s, published %s - not changed.', $country, self::percent($current), self::percent($rate)));

                continue;
            }

            $changed[] = ['country' => $country, 'from' => $current, 'to' => $rate];
            $this->line(sprintf('%s: %s -> %s', $country, self::percent($current), self::percent($rate)));

            if (! $write) {
                continue;
            }

            if ($rule) {
                // "VAT 19%" follows its rate; a name the operator wrote otherwise stays.
                $rule->update([
                    'tax_rate' => $rate,
                    'name' => str_replace(self::percent($current), self::percent($rate), (string) $rule->name),
                ]);
            } else {
                TaxRule::create(['country' => $country, 'state' => '', 'name' => 'VAT '.self::percent($rate), 'tax_rate' => $rate, 'is_default' => true]);
            }
        }

        $missing = array_values(array_diff(EuVatRates::MEMBER_STATES, array_keys($published['rates'])));

        if (! $write) {
            $this->info(sprintf('Dry run, nothing written - source: %s, differences: %d%s', $published['source'], count($changed), $missing ? ' | no rate found for: '.implode(', ', $missing) : ''));

            return self::SUCCESS;
        }

        Setting::set('TaxRatesCheckedAt', now()->toDateTimeString());
        Setting::set('TaxRatesSource', $published['source']);

        // The home rate is told once per published value, not every morning.
        $homeNotice = $homeDiffers ? $homeDiffers['country'].':'.$homeDiffers['to'] : '';
        $tellHome = $homeDiffers !== null && Setting::get('TaxRatesHomeNotice', '') !== $homeNotice;
        Setting::set('TaxRatesHomeNotice', $homeNotice);

        if ($changed || $tellHome) {
            $this->tellStaff($published['source'], $changed, $tellHome ? $homeDiffers : null);
        }

        run_hook('TaxRatesUpdated', ['source' => $published['source'], 'changed' => $changed, 'missing' => $missing]);
        Log::info('Tax rates updated', ['source' => $published['source'], 'changed' => $changed, 'missing' => $missing]);

        $this->info(sprintf(
            'VAT rates checked against %s - changed: %s%s',
            $published['source'],
            $changed ? implode(', ', array_column($changed, 'country')) : 'none',
            $missing ? ' | no rate found for: '.implode(', ', $missing) : ''
        ));

        return self::SUCCESS;
    }

    /** 19.0 → "19%", 25.5 → "25.5%", no rule → "-". */
    private static function percent(?float $rate): string
    {
        return $rate === null ? '-' : rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.').'%';
    }

    /**
     * @param  list<array{country: string, from: float|null, to: float}>  $changed
     * @param  array{country: string, from: float|null, to: float}|null  $home
     */
    private function tellStaff(string $source, array $changed, ?array $home): void
    {
        try {
            $to = Setting::get('Email', null);
            if (! $to) {
                return;
            }

            $lines = ['Source: '.$source, ''];
            if ($changed) {
                $lines[] = 'Standard VAT rates changed in the tax rules:';
                foreach ($changed as $change) {
                    $lines[] = sprintf('  %s  %s -> %s', $change['country'], self::percent($change['from']), self::percent($change['to']));
                }
                $lines[] = 'Documents already issued keep the rate they were issued at.';
                $lines[] = '';
            }
            if ($home) {
                $lines[] = sprintf('NOT changed - %s is the shop\'s own country: the rules say %s, the published standard rate is %s.', $home['country'], self::percent($home['from']), self::percent($home['to']));
                $lines[] = 'Change it by hand on the tax rules page if that is right.';
                $lines[] = '';
            }
            $lines[] = 'Page: '.route('admin.config.tax');

            Mail::raw(implode("\n", $lines), fn ($m) => $m->to($to)->subject('VAT RATES CHANGED - '.implode(', ', array_column($home ? [...$changed, $home] : $changed, 'country'))));
        } catch (\Throwable $e) {
            Log::error('Staff could not be told of changed VAT rates', ['error' => $e->getMessage()]);
        }
    }
}
