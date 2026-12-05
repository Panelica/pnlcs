<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ServiceUsageMetric extends Model
{
    protected $fillable = [
        'service_id',
        'metric_key',
        'label',
        'unit',
        'icon',
        'icon_client',
        'sort_order',
        'used',
        'limit',
        'measured_at',
    ];

    protected function casts(): array
    {
        return [
            'used' => 'integer',
            'limit' => 'integer',
            'sort_order' => 'integer',
            'measured_at' => 'datetime',
        ];
    }

    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
