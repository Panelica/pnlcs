<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class InvoiceItemGroup extends Model
{
    protected $fillable = ['parent_id', 'name'];

    protected function casts(): array
    {
        return ['parent_id' => 'integer'];
    }

    public function parent()
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children()
    {
        return $this->hasMany(self::class, 'parent_id')->orderBy('name');
    }

    public function items()
    {
        return $this->hasMany(InvoiceProduct::class, 'invoice_item_group_id');
    }
}
