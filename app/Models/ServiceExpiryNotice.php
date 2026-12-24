<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One expiry notice sent for a service (ServiceExpiryNoticeService): the end
 * date it was about, and which of the configured notices it was, in days
 * before that date.
 */
class ServiceExpiryNotice extends Model
{
    protected $fillable = ['service_id', 'ends_on', 'days_before'];

    protected function casts(): array
    {
        return ['ends_on' => 'date', 'days_before' => 'integer'];
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }
}
