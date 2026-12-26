<?php

declare(strict_types=1);

namespace App\Notification\Handler\Workspace;

use App\Workspace\Contract\InvitationLink;
use App\Workspace\Contract\InvitationLinks;
use App\Workspace\Contract\InvitationSent;
use Monolog\Attribute\WithMonologChannel;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Mime\Email;

/**
 * Logs what it decided, as SendTaskAssignedEmail does (ADR 0048). Ids only: never the address,
 * the name of the workspace or the link.
 */
#[AsMessageHandler(bus: 'event.bus')]
#[WithMonologChannel('notification')]
final readonly class SendInvitationEmail
{
    /** Line and paragraph breaks, other control characters, and marks that turn the direction of the text. */
    private const string BREAKS_THE_LINE = '/[\p{Cc}\p{Zl}\p{Zp}\p{Bidi_Control}]+/u';

    public function __construct(
        private InvitationLinks $links,
        private MailerInterface $mailer,
        private LoggerInterface $logger,
        #[Autowire(env: 'FRONTEND_URL')]
        private string $frontendUrl,
    ) {
    }

    public function __invoke(InvitationSent $event): void
    {
        // Saved in the transaction of this message: when the send fails, the invitation keeps no link.
        $link = $this->links->replaceLinkOf($event->invitationId);

        if (null === $link) {
            $this->logger->info('Invitation email not sent', [
                'invitation_id' => $event->invitationId->toRfc4122(),
                'reason' => 'not_waiting',
            ]);

            return;
        }

        $this->mailer->send($this->email($link));
        $this->logger->info('Invitation email sent', ['invitation_id' => $event->invitationId->toRfc4122()]);
    }

    private function email(InvitationLink $link): Email
    {
        $workspaceName = $this->onOneLine($link->workspaceName);
        $invites = null === $link->inviterName ? 'You are invited' : sprintf('%s invites you', $this->onOneLine($link->inviterName));

        return (new Email())
            ->to($link->email)
            ->subject(sprintf('%s to "%s"', $invites, $workspaceName))
            ->text(<<<TEXT
                {$invites} to join the workspace "{$workspaceName}".
                Your role there: {$link->role}.

                Open the link to accept or decline:
                {$this->frontendUrl}/invitation#{$link->token}

                The invitation is valid until {$link->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('j F Y, H:i')} UTC.
                If you did not expect it, decline it there or ignore this email.

                TEXT);
    }

    private function onOneLine(string $name): string
    {
        return trim(preg_replace(self::BREAKS_THE_LINE, ' ', $name) ?? throw new \LogicException('A name is valid UTF-8.'));
    }
}
