<?php

declare(strict_types=1);

namespace App\Notification\Handler\Auth;

use App\Auth\Contract\IssuedPasswordResetLink;
use App\Auth\Contract\PasswordResetLinks;
use App\Auth\Contract\PasswordResetRequested;
use App\Auth\Contract\UserDirectory;
use App\Notification\Enum\NoPasswordResetEmailReason;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * Logs what it decided, as SendTaskAssignedEmail does (ADR 0048). The user's id only: never the
 * address or the link.
 */
#[AsMessageHandler(bus: 'event.bus')]
#[WithMonologChannel('notification')]
final readonly class SendPasswordResetEmail
{
    public function __construct(
        private UserDirectory $users,
        private PasswordResetLinks $links,
        private MailerInterface $mailer,
        private LoggerInterface $logger,
        #[Autowire(env: 'FRONTEND_URL')]
        private string $frontendUrl,
    ) {
    }

    public function __invoke(PasswordResetRequested $event): void
    {
        $emailAddress = $this->users->findEmailById($event->userId);
        if (null === $emailAddress) {
            $this->logNotSent($event, NoPasswordResetEmailReason::USER_GONE);

            return;
        }

        try {
            $recipient = new Address($emailAddress);
        } catch (RfcComplianceException) {
            // Registration accepts a little more than Mime does. A retry would not help, and the error names the address.
            $this->logNotSent($event, NoPasswordResetEmailReason::UNUSABLE_ADDRESS);

            return;
        }

        // Saved in the transaction of this message: when the send fails, the user keeps the link they had.
        $link = $this->links->replaceLinkOf($event->userId, $event->requestedAt);
        if (null === $link) {
            $this->logNotSent($event, NoPasswordResetEmailReason::TOO_LATE);

            return;
        }

        $this->mailer->send($this->email($recipient, $link));
        $this->logger->info('Password reset email sent', ['user_id' => $event->userId]);
    }

    private function logNotSent(PasswordResetRequested $event, NoPasswordResetEmailReason $reason): void
    {
        $this->logger->log($reason->logLevel(), 'Password reset email not sent', [
            'user_id' => $event->userId,
            'reason' => $reason->value,
        ]);
    }

    private function email(Address $recipient, IssuedPasswordResetLink $link): Email
    {
        return (new Email())
            ->to($recipient)
            ->subject('Set a new password')
            ->text(<<<TEXT
                Someone asked for a new password for your account.

                Open the link to set it:
                {$this->frontendUrl}/reset-password#{$link->token}

                The link works once, until {$link->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('j F Y, H:i')} UTC.
                If it was not you, ignore this email: your password stays as it is.

                TEXT);
    }
}
