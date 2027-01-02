<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * The discount a client group gets on one product group, in place of the
 * group's general discount. Zero keeps that product group at full price.
 *
 * With a basis other than 'fixed' the discount grows by volume: the
 * percentage here is given below the first threshold, and each tier gives its
 * own from its threshold on.
 */
class ClientGroupDiscount extends Model
{
    /** One percentage, whatever the client holds. */
    public const BASIS_FIXED = 'fixed';

    /** By the client's active, paid-for products of the product group. */
    public const BASIS_COUNT = 'count';

    /** By the amount invoiced to the client in the product group over the last full month. */
    public const BASIS_INVOICED_MONTH = 'invoiced_month';

    /** By the amount invoiced to the client in the product group over the last twelve full months. */
    public const BASIS_INVOICED_YEAR = 'invoiced_year';

    public const BASES = [self::BASIS_FIXED, self::BASIS_COUNT, self::BASIS_INVOICED_MONTH, self::BASIS_INVOICED_YEAR];

    protected $fillable = ['client_group_id', 'product_group_id', 'discount_percent', 'basis'];

    protected $attributes = ['basis' => self::BASIS_FIXED];

    protected function casts(): array
    {
        return ['discount_percent' => 'decimal:2'];
    }

    /** @return BelongsTo<ClientGroup, $this> */
    public function clientGroup(): BelongsTo
    {
        return $this->belongsTo(ClientGroup::class);
    }

    /** @return BelongsTo<ProductGroup, $this> */
    public function productGroup(): BelongsTo
    {
        return $this->belongsTo(ProductGroup::class);
    }

    /** @return HasMany<ClientGroupDiscountTier, $this> */
    public function tiers(): HasMany
    {
        return $this->hasMany(ClientGroupDiscountTier::class)->orderBy('threshold');
    }

    /** Whether the discount depends on what the client holds or was invoiced. */
    public function byVolume(): bool
    {
        return $this->basis !== self::BASIS_FIXED && $this->tiers->isNotEmpty();
    }

    /**
     * The percentage at a measured volume: that of the highest tier reached,
     * or the one given below the first threshold.
     */
    public function percentAt(float $volume): float
    {
        $reached = $this->tiers->filter(fn (ClientGroupDiscountTier $tier) => (float) $tier->threshold <= $volume)->last();

        return (float) ($reached !== null ? $reached->discount_percent : $this->discount_percent);
    }

    /** The highest percentage this discount can give. */
    public function highestPercent(): float
    {
        return max((float) $this->discount_percent, $this->byVolume() ? (float) $this->tiers->max('discount_percent') : 0.0);
    }
}
