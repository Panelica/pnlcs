<?php

namespace App\Enums;

enum AddonExecutionStatus: string
{
    case NotConfigured = 'not_configured';
    case Pending = 'pending';
    case Processing = 'processing';
    case Completed = 'completed';
    case Failed = 'failed';
    case Retry = 'retry';
    case Cancelled = 'cancelled';
    case ManualRequired = 'manual_required';
    case Unsupported = 'unsupported';

    public function isFinished(): bool
    {
        return in_array($this, [
            self::Completed,
            self::Failed,
            self::Cancelled,
            self::ManualRequired,
            self::Unsupported,
        ], true);
    }

    public function isRetryable(): bool
    {
        return in_array($this, [self::Pending, self::Retry], true);
    }
}
