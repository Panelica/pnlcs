<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One step of a discount by volume: the percentage a client group is given
 * on a product group from a threshold on. What the threshold counts - active
 * products or an invoiced amount - is the basis of its ClientGroupDiscount.
 */
class ClientGroupDiscountTier extends Model
{
    protected $fillable = ['client_group_discount_id', 'threshold', 'discount_percent'];

    protected function casts(): array
    {
        return ['threshold' => 'decimal:2', 'discount_percent' => 'decimal:2'];
    }

    /** @return BelongsTo<ClientGroupDiscount, $this> */
    public function discount(): BelongsTo
    {
        return $this->belongsTo(ClientGroupDiscount::class, 'client_group_discount_id');
    }
}
