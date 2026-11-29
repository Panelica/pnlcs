<?php

namespace App\Enums;

enum AddonOperation: string
{
    case Increment = 'increment';
    case Decrement = 'decrement';
    case Set = 'set';
    case Attach = 'attach';
    case Detach = 'detach';

    public function usesNumericValue(): bool
    {
        return in_array($this, [self::Increment, self::Decrement, self::Set], true);
    }

    public function isRemoval(): bool
    {
        return in_array($this, [self::Decrement, self::Detach], true);
    }
}
