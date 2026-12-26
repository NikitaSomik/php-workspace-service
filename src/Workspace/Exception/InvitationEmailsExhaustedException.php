<?php

declare(strict_types=1);

namespace App\Workspace\Exception;

use App\Shared\Http\ActionableException;
use App\Shared\Http\RetryableException;

final class InvitationEmailsExhaustedException extends \DomainException implements ActionableException, RetryableException
{
    private function __construct(
        private readonly int $retryAfterSeconds,
    ) {
        parent::__construct('This email has got as many messages from this workspace as it may without an answer. Try again later.');
    }

    public static function until(\DateTimeImmutable $allowedAgainAt, \DateTimeImmutable $now): self
    {
        return new self($allowedAgainAt->getTimestamp() - $now->getTimestamp());
    }

    public function retryAfterSeconds(): int
    {
        return $this->retryAfterSeconds;
    }

    public function errorCode(): string
    {
        return 'invitation_emails_exhausted';
    }

    public function errorTitle(): string
    {
        return 'Too many messages to this email';
    }

    public function errorMeta(): array
    {
        return [];
    }
}
