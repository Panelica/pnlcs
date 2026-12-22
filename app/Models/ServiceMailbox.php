<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A mailbox of a service as its server last reported it: how much it holds,
 * its limit (0 = none), and when the customer was last warned that it is
 * nearly full (MailboxUsageWarningService).
 */
class ServiceMailbox extends Model
{
    protected $fillable = ['service_id', 'address', 'used', 'limit', 'warning_sent_at'];

    protected function casts(): array
    {
        return ['used' => 'integer', 'limit' => 'integer', 'warning_sent_at' => 'datetime'];
    }

    /** @return BelongsTo<Service, $this> */
    public function service(): BelongsTo
    {
        return $this->belongsTo(Service::class);
    }

    /** How full the mailbox is, in whole percent; 0 without a limit. */
    public function percent(): int
    {
        return $this->limit > 0 ? (int) floor($this->used * 100 / $this->limit) : 0;
    }
}
