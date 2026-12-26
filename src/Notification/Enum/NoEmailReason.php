<?php

declare(strict_types=1);

namespace App\Notification\Enum;

use Psr\Log\LogLevel;

/**
 * Why the worker sent no email about an assignment, as its log record says (ADR 0048).
 */
enum NoEmailReason: string
{
    case SELF_ASSIGNED = 'self_assigned';
    case HANDED_ON = 'handed_on';
    case TASK_GONE = 'task_gone';
    case NO_ADDRESS = 'no_address';
    case UNUSABLE_ADDRESS = 'unusable_address';

    /**
     * The work going as designed is `info`; an assignee without an address, or with one no email can be sent to, should not happen.
     *
     * @return LogLevel::INFO|LogLevel::WARNING
     */
    public function logLevel(): string
    {
        if (self::NO_ADDRESS === $this || self::UNUSABLE_ADDRESS === $this) {
            return LogLevel::WARNING;
        }

        return LogLevel::INFO;
    }
}
