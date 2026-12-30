<?php

declare(strict_types=1);

namespace App\Task\ValueObject;

use Symfony\Component\Uid\Uuid;

final readonly class TaskOrigin
{
    public \DateTimeImmutable $saidAt;

    public function __construct(
        public Uuid $meetingId,
        public int $userId,
        \DateTimeImmutable $saidAt,
    ) {
        $this->saidAt = $saidAt->setTimezone(new \DateTimeZone('UTC'));
    }
}
