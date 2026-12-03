<?php

namespace App\Models;

use App\Services\ExchangeRateService;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class Currency extends Model
{
    use HasFactory;

    protected $fillable = ['code', 'prefix', 'suffix', 'format', 'rate', 'is_default'];

    protected function casts(): array
    {
        return ['rate' => 'decimal:5', 'is_default' => 'boolean', 'format' => 'integer'];
    }

    /**
     * How an amount in this currency is written: the decimal mark, then what
     * groups the thousands. 1 is what every amount looked like before the
     * column was read, so a shop that never chose keeps it. A lira or a euro
     * price reads 1.234,56 in Turkey and most of Europe; 1,234.56 there is a
     * number the customer has to translate. Space-grouped amounts use a
     * no-break space so a price never breaks across two lines.
     */
    public const FORMATS = [
        1 => ['.', ','],
        2 => [',', '.'],
        3 => [',', "\u{00A0}"],
        4 => ['.', ''],
    ];

    /**
     * Written the way the language of the page writes numbers, instead of one
     * fixed way: 1.234,56 on an Italian or German page, 1,234.56 on an
     * English one, 1 234,56 on a French or Polish one. A shop that sells in
     * one currency to customers in several languages has no single right
     * answer among FORMATS. The marks come from the intl extension (CLDR);
     * without it, format 1.
     */
    public const FORMAT_BY_LANGUAGE = 5;

    /** @var array<string, array{0: string, 1: string}> */
    private static array $languageSeparators = [];

    /**
     * Every value the format column accepts.
     *
     * @return list<int>
     */
    public static function formatChoices(): array
    {
        return [...array_keys(self::FORMATS), self::FORMAT_BY_LANGUAGE];
    }

    /**
     * The decimal mark and what groups the thousands, for this currency.
     *
     * @return array{0: string, 1: string}
     */
    public function separators(): array
    {
        if ((int) $this->format === self::FORMAT_BY_LANGUAGE) {
            return self::languageSeparators((string) app()->getLocale());
        }

        return self::FORMATS[(int) $this->format] ?? self::FORMATS[1];
    }

    /**
     * How a language writes an amount, in Western digits whatever the
     * language's own are: the amount itself is still written by
     * number_format(). A grouping space becomes a no-break space, as in
     * FORMATS.
     *
     * @return array{0: string, 1: string}
     */
    public static function languageSeparators(string $locale): array
    {
        if (isset(self::$languageSeparators[$locale])) {
            return self::$languageSeparators[$locale];
        }

        if (! class_exists(\NumberFormatter::class)) {
            return self::FORMATS[1];
        }

        try {
            $formatter = new \NumberFormatter(str_replace('_', '-', $locale).'@numbers=latn', \NumberFormatter::DECIMAL);
            $decimal = (string) $formatter->getSymbol(\NumberFormatter::MONETARY_SEPARATOR_SYMBOL);
            $thousands = (string) $formatter->getSymbol(\NumberFormatter::MONETARY_GROUPING_SEPARATOR_SYMBOL);
        } catch (\Throwable) {
            return self::FORMATS[1];
        }

        if ($decimal === '') {
            return self::FORMATS[1];
        }

        return self::$languageSeparators[$locale] = [$decimal, $thousands === ' ' ? "\u{00A0}" : $thousands];
    }

    /** The number alone, two decimals, in this currency's format. */
    public function number(float|int|string|null $amount): string
    {
        [$decimal, $thousands] = $this->separators();

        return number_format((float) $amount, 2, $decimal, $thousands);
    }

    public static function getDefault(): ?self
    {
        return static::where('is_default', true)->first();
    }

    /**
     * How many units of the shop (default) currency one unit of $fromCode is
     * worth. Rates are stored against the default currency, whose own rate is
     * 1; a currency the site has no row for is asked of the live rate
     * providers instead. Null when nothing can produce a rate.
     */
    public static function rateToShop(string $fromCode): ?float
    {
        $shop = static::getDefault();
        if (! $shop) {
            return null;
        }

        $from = strtoupper(trim($fromCode));
        if ($from === '' || $from === strtoupper((string) $shop->code)) {
            return 1.0;
        }

        $currency = static::where('code', $from)->first();
        if ($currency && (float) $currency->rate > 0) {
            $base = (float) $shop->rate > 0 ? (float) $shop->rate : 1.0;

            return $base / (float) $currency->rate;
        }

        return app(ExchangeRateService::class)->rate($from, (string) $shop->code);
    }

    /** A foreign-currency amount in the shop's currency, or null when no rate exists. */
    public static function toShop(float $amount, string $fromCode): ?float
    {
        $rate = static::rateToShop($fromCode);

        return $rate === null ? null : $amount * $rate;
    }

    /**
     * The sign of the currency without its own code, for a label that already
     * names the code: "$" for the default "$" + " USD", "zł" for " zł", and
     * nothing when prefix and suffix say no more than the code does.
     */
    public function symbol(): string
    {
        $sign = str_ireplace((string) $this->code, '', $this->prefix.' '.$this->suffix);

        return trim((string) preg_replace('/\s+/u', ' ', $sign));
    }

    public function formatAmount(float $amount): string
    {
        return $this->prefix.$this->number($amount).$this->suffix;
    }
}
