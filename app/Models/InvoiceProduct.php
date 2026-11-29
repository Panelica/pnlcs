<?php
namespace App\Models;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Factories\HasFactory;

class InvoiceProduct extends Model {
    use HasFactory;

    protected $fillable = ["name", "price", "unit", "tax_rate", "tax_label", "tax_rule_id", "invoice_item_group_id"];
    protected function casts(): array { return ["price" => "decimal:2", "tax_rate" => "decimal:2", "tax_rule_id" => "integer"]; }

    public function taxRule() { return $this->belongsTo(TaxRule::class); }

    public function group() { return $this->belongsTo(InvoiceItemGroup::class, 'invoice_item_group_id'); }
}
