<?php

namespace Modules\Addons\BankPayments\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Modules\Addons\BankPayments\Services\InvoiceMatcher;

class BankTransaction extends Model
{
    use HasFactory;

    protected $table = 'bank_transactions';

    protected $fillable = [
        'bank_message_id', 'source', 'import_file', 'bank', 'operation_type', 'transaction_date',
        'amount', 'currency', 'sender_name', 'sender_account',
        'recipient_account', 'reference', 'raw_payload', 'fingerprint',
        'matching_status', 'matching_score', 'matching_reason', 'matched_at',
        'verified_at', 'verification_source', 'verification_file',
    ];

    protected function casts(): array
    {
        return [
            'transaction_date' => 'date',
            'amount' => 'decimal:2',
            'raw_payload' => 'array',
            'matching_score' => 'integer',
            'matched_at' => 'datetime',
            'verified_at' => 'datetime',
        ];
    }

    public function scorePercent(): int
    {
        return (int) round(((int) ($this->matching_score ?? 0)) / InvoiceMatcher::MAX_SCORE * 100);
    }

    public function verificationLabel(): string
    {
        if ($this->verified_at === null) {
            return __('bank-payments::matches.unconfirmed');
        }

        return match ($this->verification_source) {
            'csv' => __('bank-payments::matches.verified_csv'),
            'mt940' => __('bank-payments::matches.verified_mt940'),
            'camt053' => __('bank-payments::matches.verified_camt053'),
            default => __('bank-payments::matches.verified'),
        };
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(BankMessage::class, 'bank_message_id');
    }

    public function matches(): HasMany
    {
        return $this->hasMany(BankMatch::class)->orderBy('rank');
    }

    public function import(): HasOne
    {
        return $this->hasOne(BankImport::class, 'bank_transaction_id');
    }
}
