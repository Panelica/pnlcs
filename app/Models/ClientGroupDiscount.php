<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The discount a client group gets on one product group, in place of the
 * group's general discount. Zero keeps that product group at full price.
 */
class ClientGroupDiscount extends Model
{
    protected $fillable = ['client_group_id', 'product_group_id', 'discount_percent'];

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
}
