<?php

declare(strict_types=1);

namespace App\Workspace\Exception;

use App\Shared\Http\ActionableException;
use App\Shared\Http\RetryableException;

final class UnansweredInvitationsException extends \DomainException implements ActionableException, RetryableException
{
    private function __construct(
        private readonly int $retryAfterSeconds,
    ) {
        parent::__construct('Too many of the invitations you sent in the last 24 hours were not accepted. Try again later.');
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
        return 'unanswered_invitations';
    }

    public function errorTitle(): string
    {
        return 'Too many unanswered invitations';
    }

    public function errorMeta(): array
    {
        return [];
    }
}
