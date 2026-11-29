<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Account-level audit trail for one administrator.
 *
 * It records sign-ins, password/profile changes, two-factor changes and
 * remembered browsers, and keeps only the last 31 days.
 */
class AdminActivity extends Model
{
    protected $table = 'admin_activity_logs';

    public const RETENTION_DAYS = 31;

    public const LOGIN = 'login';
    public const LOGOUT = 'logout';
    public const PASSWORD_CHANGED = 'password_changed';
    public const PROFILE_UPDATED = 'profile_updated';
    public const TWO_FACTOR_ENABLED = 'two_factor_enabled';
    public const TWO_FACTOR_DISABLED = 'two_factor_disabled';
    public const TRUSTED_DEVICE_ADDED = 'trusted_device_added';
    public const TRUSTED_DEVICE_REMOVED = 'trusted_device_removed';

    protected $fillable = [
        'admin_id', 'event', 'meta', 'ip_address', 'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'meta' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }

    public static function record(Admin $admin, string $event, array $meta = []): self
    {
        $request = request();

        $activity = static::create([
            'admin_id' => $admin->id,
            'event' => $event,
            'meta' => $meta ?: null,
            'ip_address' => $request?->ip(),
            'user_agent' => $request?->userAgent()
                ? Str::limit($request->userAgent(), 255, '')
                : null,
        ]);

        static::where('admin_id', $admin->id)
            ->where('created_at', '<', now()->subDays(self::RETENTION_DAYS))
            ->delete();

        return $activity;
    }

    public function label(): string
    {
        return __('admin.activity.'.$this->event);
    }
}
