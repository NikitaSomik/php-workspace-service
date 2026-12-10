<?php

declare(strict_types=1);

namespace App\Auth\Contract\Signal;

use App\Shared\Contract\Signal;
use Symfony\Component\Messenger\Attribute\AsMessage;

/**
 * Tells Meet and Transcript to forget what they keep for the access token with this id; its
 * body is the contract in docs/messages (ADR 0045, 0046).
 */
#[AsMessage(serializedTypeName: 'auth.logged_out')]
final readonly class LoggedOut implements Signal
{
    public function __construct(
        public string $jti,
    ) {
    }
}
