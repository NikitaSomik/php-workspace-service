<?php

declare(strict_types=1);

namespace App\Workspace\Entity;

use App\Workspace\Enum\InvitationStatus;
use App\Workspace\Enum\WorkspaceRole;
use App\Workspace\Exception\InvitationEmailsExhaustedException;
use App\Workspace\Exception\InvitationNotFoundException;
use App\Workspace\Repository\InvitationRepository;
use App\Workspace\ValueObject\InvitationToken;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: InvitationRepository::class)]
#[ORM\Table(name: 'workspace_invitations')]
#[ORM\UniqueConstraint(name: 'uniq_workspace_invitations_workspace_email_waiting', columns: ['workspace_id', 'email'], options: ['where' => "((status)::text = 'waiting'::text)"])]
#[ORM\UniqueConstraint(name: 'uniq_workspace_invitations_link_hash', columns: ['link_hash'])]
#[ORM\Index(name: 'idx_workspace_invitations_workspace_created', columns: ['workspace_id', 'created_at', 'id'])]
#[ORM\Index(name: 'idx_workspace_invitations_sender_message', columns: ['last_sender_id', 'last_message_at'])]
class Invitation
{
    /** The longest email an account may have. */
    public const int EMAIL_MAX_LENGTH = 180;

    private const string LIFETIME = '+7 days';

    private const int MAX_MESSAGES = 4;

    /** After this long without a message to the email, the count of them starts anew. */
    private const string QUIET_PERIOD = '+7 days';

    #[ORM\Column(length: self::EMAIL_MAX_LENGTH)]
    private string $email;

    /** An invitation nobody answered stays `waiting` here after its expiry: see statusAt(). */
    #[ORM\Column(length: 20, enumType: InvitationStatus::class)]
    private InvitationStatus $status = InvitationStatus::WAITING;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $expiresAt;

    /** When it was accepted, declined or cancelled; one that expired ended at its expiry. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    /** SHA-256 of the token in the link; null until the email is sent. */
    #[ORM\Column(length: 64, nullable: true)]
    private ?string $linkHash = null;

    /** Messages to the email from this workspace, those of its earlier invitations included. */
    #[ORM\Column]
    private int $messageCount = 1;

    /** When the last message was published, not when the worker sent it. */
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $lastMessageAt;

    #[ORM\Column]
    private int $lastSenderId;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: UuidType::NAME, unique: true)]
        private Uuid $id,

        #[ORM\ManyToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private Workspace $workspace,

        string $email,

        #[ORM\Column(length: 20, enumType: WorkspaceRole::class)]
        private WorkspaceRole $role,

        #[ORM\Column]
        private int $inviterId,

        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $createdAt,
    ) {
        $this->email = mb_strtolower($email);
        $this->expiresAt = $createdAt->modify(self::LIFETIME);
        $this->lastMessageAt = $createdAt;
        $this->lastSenderId = $inviterId;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getWorkspace(): Workspace
    {
        return $this->workspace;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getRole(): WorkspaceRole
    {
        return $this->role;
    }

    public function getInviterId(): int
    {
        return $this->inviterId;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getExpiresAt(): \DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function getLastMessageAt(): \DateTimeImmutable
    {
        return $this->lastMessageAt;
    }

    public function statusAt(\DateTimeImmutable $now): InvitationStatus
    {
        if (InvitationStatus::WAITING === $this->status && $now >= $this->expiresAt) {
            return InvitationStatus::EXPIRED;
        }

        return $this->status;
    }

    public function isFor(string $email): bool
    {
        return $this->email === mb_strtolower($email);
    }

    public function hasLink(InvitationToken $token): bool
    {
        return $this->linkHash === $token->hash();
    }

    public function replaceLink(InvitationToken $token): void
    {
        $this->linkHash = $token->hash();
    }

    /** So that cancelling and inviting again does not start the count anew. */
    public function takeOverMessageCountOf(self $previous): void
    {
        $this->messageCount = $previous->countWithOneMoreAt($this->createdAt);
    }

    /** One that expired waits again, unless it was ended. */
    public function sendAgain(int $senderId, \DateTimeImmutable $now): void
    {
        if (InvitationStatus::WAITING !== $this->status) {
            throw new InvitationNotFoundException();
        }

        $this->messageCount = $this->countWithOneMoreAt($now);
        $this->lastMessageAt = $now;
        $this->lastSenderId = $senderId;
        $this->expiresAt = $now->modify(self::LIFETIME);
    }

    public function accept(\DateTimeImmutable $now): void
    {
        $this->endAs(InvitationStatus::ACCEPTED, $now);
    }

    public function decline(\DateTimeImmutable $now): void
    {
        $this->endAs(InvitationStatus::DECLINED, $now);
    }

    public function cancel(\DateTimeImmutable $now): void
    {
        $this->endAs(InvitationStatus::CANCELLED, $now);
    }

    /** Lets the email be invited again: an email has one invitation stored as waiting. It can no longer be sent again. */
    public function endExpired(\DateTimeImmutable $now): void
    {
        if (InvitationStatus::EXPIRED !== $this->statusAt($now)) {
            throw new \LogicException('Only an invitation past its expiry can be ended as expired.');
        }

        $this->status = InvitationStatus::EXPIRED;
    }

    private function countWithOneMoreAt(\DateTimeImmutable $now): int
    {
        $startsAnewAt = $this->lastMessageAt->modify(self::QUIET_PERIOD);

        if (InvitationStatus::ACCEPTED === $this->status || $now >= $startsAnewAt) {
            return 1;
        }

        if ($this->messageCount >= self::MAX_MESSAGES) {
            throw InvitationEmailsExhaustedException::until($startsAnewAt, $now);
        }

        return $this->messageCount + 1;
    }

    private function endAs(InvitationStatus $status, \DateTimeImmutable $now): void
    {
        $this->ensureWaiting($now);
        $this->status = $status;
        $this->endedAt = $now;
    }

    private function ensureWaiting(\DateTimeImmutable $now): void
    {
        if (InvitationStatus::WAITING !== $this->statusAt($now)) {
            throw new InvitationNotFoundException();
        }
    }
}
