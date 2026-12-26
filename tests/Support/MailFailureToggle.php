<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Mailer\Event\MessageEvent;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;

/**
 * Fails the next sends of an email at the transport, before Mailer's logger counts them, so
 * that a test sees only the emails that went out.
 */
final class MailFailureToggle
{
    private int $sendsToFail = 0;
    private string $error = '';

    public function failNextSends(int $count, string $error = 'Simulated failure of the mail server.'): void
    {
        $this->sendsToFail = $count;
        $this->error = $error;
    }

    public function onMessage(MessageEvent $event): void
    {
        if ($event->isQueued() || 0 === $this->sendsToFail) {
            return;
        }

        --$this->sendsToFail;

        throw new UnexpectedResponseException($this->error, 550);
    }
}
