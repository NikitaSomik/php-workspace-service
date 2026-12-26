<?php

declare(strict_types=1);

namespace App\Auth\Entity;

use App\Auth\Repository\PasswordResetLinkRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/** The one link a user may have; the next one takes its row, also when it is used (ADR 0061). */
#[ORM\Entity(repositoryClass: PasswordResetLinkRepository::class)]
#[ORM\Table(name: 'password_reset_links')]
#[ORM\UniqueConstraint(name: 'uniq_password_reset_links_token_hash', columns: ['token_hash'])]
final class PasswordResetLink
{
    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $usedAt = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\OneToOne]
        #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
        private User $user,

        #[ORM\Column(length: 64)]
        private string $tokenHash,

        #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
        private \DateTimeImmutable $expiresAt,
    ) {
    }

    public function getUser(): User
    {
        return $this->user;
    }

    /** Kept, not deleted: an older request whose letter comes later must still find that it is late. */
    public function markUsed(\DateTimeImmutable $at): void
    {
        $this->usedAt = $at;
    }
}
