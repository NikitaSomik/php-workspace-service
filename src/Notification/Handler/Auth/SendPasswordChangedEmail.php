<?php

declare(strict_types=1);

namespace App\Notification\Handler\Auth;

use App\Auth\Contract\PasswordChanged;
use App\Auth\Contract\UserDirectory;
use App\Notification\Enum\NoPasswordEmailReason;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;

/**
 * So that an owner who did not change it learns of it. Logs what it decided, as
 * SendPasswordResetEmail does.
 */
#[AsMessageHandler(bus: 'event.bus')]
#[WithMonologChannel('notification')]
final readonly class SendPasswordChangedEmail
{
    public function __construct(
        private UserDirectory $users,
        private MailerInterface $mailer,
        private LoggerInterface $logger,
        #[Autowire(env: 'FRONTEND_URL')]
        private string $frontendUrl,
    ) {
    }

    public function __invoke(PasswordChanged $event): void
    {
        $emailAddress = $this->users->findEmailById($event->userId);
        if (null === $emailAddress) {
            $this->logNotSent($event, NoPasswordEmailReason::USER_GONE);

            return;
        }

        try {
            $recipient = new Address($emailAddress);
        } catch (RfcComplianceException) {
            // As in SendPasswordResetEmail: a retry would not help, and the error names the address.
            $this->logNotSent($event, NoPasswordEmailReason::UNUSABLE_ADDRESS);

            return;
        }

        $this->mailer->send($this->email($recipient));
        $this->logger->info('Password changed email sent', ['user_id' => $event->userId]);
    }

    private function logNotSent(PasswordChanged $event, NoPasswordEmailReason $reason): void
    {
        $this->logger->log($reason->logLevel(), 'Password changed email not sent', [
            'user_id' => $event->userId,
            'reason' => $reason->value,
        ]);
    }

    private function email(Address $recipient): Email
    {
        return (new Email())
            ->to($recipient)
            ->subject('Your password was changed')
            ->text(<<<TEXT
                The password of your account was changed, and you were signed out on every device.
                If it was you, there is nothing to do.

                If it was not you, someone may be reading your email. Secure your mailbox first,
                then ask for a new link:
                {$this->frontendUrl}/forgot-password

                TEXT);
    }
}
