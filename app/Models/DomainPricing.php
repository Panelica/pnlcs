<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;

class DomainPricing extends Model {
    protected $table = "domain_pricing";
    protected $fillable = [
        "extension", "category", "is_popular", "register_price", "transfer_price", "renew_price", "restore_price", "privacy_price",
        "margin_percent", "sync_prices",
        "dns_management", "email_forwarding", "id_protection", "epp_code",
        "auto_registrar", "grace_period", "redemption_grace_period",
        "min_years", "max_years", "sort_order", "enabled"
    ];
    protected function casts(): array {
        return [
            "dns_management"  => "boolean",
            "email_forwarding" => "boolean",
            "id_protection"   => "boolean",
            "epp_code"        => "boolean",
            "enabled"         => "boolean",
            "is_popular"      => "boolean",
            "register_price"  => "float",
            "transfer_price"  => "float",
            "renew_price"     => "float",
            "restore_price"   => "float",
            "privacy_price"   => "float",
            "margin_percent"  => "float",
            "sync_prices"     => "boolean",
        ];
    }

    /**
     * The extensions a registrar's price sync may write: those it registers
     * automatically, less those the operator keeps at their own prices.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, self>
     */
    public static function syncableFor(string $registrar): \Illuminate\Database\Eloquent\Collection
    {
        return self::whereNotNull('auto_registrar')->where('sync_prices', true)->get()
            ->filter(fn (self $tld) => strtolower(trim((string) $tld->auto_registrar)) === strtolower($registrar))
            ->values();
    }

    /** The margin the price sync applies: the extension's own, else the registrar's. */
    public function marginOr(float $registrarMargin): float
    {
        return $this->margin_percent !== null ? (float) $this->margin_percent : $registrarMargin;
    }

    /**
     * Whether a transfer of this domain needs an EPP/auth code. Some
     * registries move a name without one (.uk uses a registrar tag instead),
     * set per extension with the epp_code flag. An unknown extension asks for
     * the code, as every transfer did before.
     */
    public static function transferNeedsAuthCode(string $domain): bool
    {
        $extension = '.'.implode('.', array_slice(explode('.', strtolower(trim($domain))), 1));
        $flag = static::where('extension', $extension)->value('epp_code');

        return $flag === null ? true : (bool) $flag;
    }
}
