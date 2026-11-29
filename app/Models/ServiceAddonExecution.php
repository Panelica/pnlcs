<?php

namespace App\Models;

use App\Enums\AddonExecutionAction;
use App\Enums\AddonExecutionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ServiceAddonExecution extends Model
{
    protected $fillable = [
        'service_addon_id', 'service_id', 'client_id', 'source_invoice_id',
        'action', 'status', 'module', 'operation', 'parameter', 'value', 'unit',
        'request_payload', 'response_payload', 'result_message',
        'idempotency_key', 'claim_token', 'attempts', 'max_attempts',
        'available_at', 'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'action' => AddonExecutionAction::class,
            'status' => AddonExecutionStatus::class,
            'request_payload' => 'array',
            'response_payload' => 'array',
            'attempts' => 'integer',
            'max_attempts' => 'integer',
            'available_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function serviceAddon(): BelongsTo
    {
        return $this->belongsTo(ServiceAddon::class);
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function sourceInvoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class, 'source_invoice_id');
    }

    public function attemptHistory(): HasMany
    {
        return $this->hasMany(ServiceAddonExecutionAttempt::class, 'execution_id')->orderBy('attempt_no');
    }
}
