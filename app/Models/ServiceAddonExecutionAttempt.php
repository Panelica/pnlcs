<?php

namespace App\Models;

use App\Enums\AddonExecutionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceAddonExecutionAttempt extends Model
{
    protected $fillable = [
        'execution_id', 'attempt_no', 'status',
        'request_payload', 'response_payload', 'error',
        'started_at', 'finished_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => AddonExecutionStatus::class,
            'request_payload' => 'array',
            'response_payload' => 'array',
            'attempt_no' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function execution(): BelongsTo
    {
        return $this->belongsTo(ServiceAddonExecution::class, 'execution_id');
    }
}
