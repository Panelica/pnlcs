<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ClientGroup extends Model
{
    use HasFactory;

    protected $fillable = [
        "name", "color", "discount_percent",
        "suspend_exempt", "terminate_exempt",
    ];

    protected function casts(): array
    {
        return [
            "discount_percent" => "decimal:2",
            "suspend_exempt" => "boolean",
            "terminate_exempt" => "boolean",
        ];
    }

    public function clients(): HasMany
    {
        return $this->hasMany(Client::class, "group_id");
    }

    /**
     * The product groups this group is given a discount of their own on.
     *
     * @return HasMany<ClientGroupDiscount, $this>
     */
    public function productGroupDiscounts(): HasMany
    {
        return $this->hasMany(ClientGroupDiscount::class);
    }

    /**
     * The discount on a line of the given product group: the one set for that
     * product group when there is one - zero included, which keeps it at full
     * price - else the group's general discount. A line of no product group
     * (a domain, a manual line) takes the general discount.
     *
     * A discount that grows by volume is given here at its lowest step: what
     * a client has reached is worked out by ClientGroupDiscountService.
     */
    public function discountFor(?int $productGroupId): float
    {
        $own = $productGroupId === null
            ? null
            : $this->productGroupDiscounts->firstWhere("product_group_id", $productGroupId);

        return (float) ($own?->discount_percent ?? $this->discount_percent ?? 0);
    }

    /** Whether any line at all can be discounted for this group. */
    public function givesDiscount(): bool
    {
        return (float) $this->discount_percent > 0
            || $this->productGroupDiscounts->contains(fn (ClientGroupDiscount $own) => $own->highestPercent() > 0);
    }
}
