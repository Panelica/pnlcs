<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property-read Service|null $service
 * @property array<string, mixed>|null $payload
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $locked_until
 * @property string|null $error_code
 * @property string $status
 * @property int $attempts
 * @property int $max_attempts
 */
class ModuleQueue extends Model
{
    protected $table = 'module_queue';

    protected $fillable = [
        'service_id', 'action', 'status', 'attempts', 'max_attempts',
        'next_attempt_at', 'last_error', 'error_code', 'payload', 'completed_at',
        'locked_until', 'locked_by',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'next_attempt_at' => 'datetime',
            'completed_at' => 'datetime',
            'locked_until' => 'datetime',
        ];
    }

    public function service()
    {
        return $this->belongsTo(Service::class);
    }

    public function scopeDue($query)
    {
        return $query->where('status', 'pending')
            ->where(function ($q) {
                $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now());
            });
    }
}
