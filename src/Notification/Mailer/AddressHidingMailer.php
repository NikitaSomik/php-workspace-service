<?php

declare(strict_types=1);

namespace App\Notification\Mailer;

use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Takes email addresses out of the error of a failed send: a mail server names the recipient in
 * its reply, and Messenger logs that error and keeps it with the failed message (ADR 0048).
 */
#[AsDecorator('mailer.mailer')]
final readonly class AddressHidingMailer implements MailerInterface
{
    private const string ADDRESS = '/[^\s<>"(),;:]+@[^\s<>"\'(),;:]+/';

    public function __construct(
        private MailerInterface $mailer,
    ) {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        try {
            $this->mailer->send($message, $envelope);
        } catch (TransportExceptionInterface $failure) {
            // Not chained: the log writes the messages of the previous exceptions too.
            throw new TransportException(preg_replace(self::ADDRESS, '[address]', $failure->getMessage()) ?? 'The email was not sent.', $failure->getCode());
        }
    }
}
