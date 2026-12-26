<?php

declare(strict_types=1);

namespace App\Notification\Enum;

use Psr\Log\LogLevel;

/**
 * Why the worker sent no email about a password, as its log record says (ADR 0048).
 */
enum NoPasswordEmailReason: string
{
    case USER_GONE = 'user_gone';
    case TOO_LATE = 'too_late';
    case UNUSABLE_ADDRESS = 'unusable_address';

    /**
     * Someone with an address no email can be sent to waits in vain, so it is worth a warning.
     *
     * @return LogLevel::INFO|LogLevel::WARNING
     */
    public function logLevel(): string
    {
        if (self::UNUSABLE_ADDRESS === $this) {
            return LogLevel::WARNING;
        }

        return LogLevel::INFO;
    }
}
