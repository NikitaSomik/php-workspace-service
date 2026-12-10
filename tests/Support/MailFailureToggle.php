<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Mailer\Event\MessageEvent;

/**
 * Fails the next sends of an email at the transport, before Mailer's logger counts them, so
 * that a test sees only the emails that went out.
 */
final class MailFailureToggle
{
    private int $sendsToFail = 0;

    public function failNextSends(int $count): void
    {
        $this->sendsToFail = $count;
    }

    public function onMessage(MessageEvent $event): void
    {
        if ($event->isQueued() || 0 === $this->sendsToFail) {
            return;
        }

        --$this->sendsToFail;

        throw new \RuntimeException('Simulated failure of the mail server.');
    }
}
