<?php

declare(strict_types=1);

namespace App\Task\DTO;

use App\Task\ValueObject\TaskOrigin;
use OpenApi\Attributes as OA;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[OA\Schema(
    description: 'What was said in a meeting and led to the task. Its format is checked, not whether the meeting has such words.',
    required: ['meeting_id', 'user_id', 'said_at'],
    properties: [
        new OA\Property(property: 'meeting_id', type: 'string', format: 'uuid', example: '019b0c5e-7d1c-7c3e-9d59-0a4d5f1b2c3d'),
        new OA\Property(property: 'user_id', description: 'Who said it', type: 'integer', maximum: self::MAX_USER_ID, minimum: 1, example: 7),
        new OA\Property(property: 'said_at', description: 'When it was said, with a time zone and at most milliseconds; answered in UTC with milliseconds', type: 'string', format: 'date-time', example: '2026-12-01T10:00:03.320+00:00'),
    ]
)]
final readonly class TaskOriginDTO
{
    /** The largest value of the 32-bit origin_user_id column. */
    private const int MAX_USER_ID = 2147483647;

    /** Years 2000 to 2999: past 9999, which a time zone can reach, a moment cannot be read back from the database. */
    private const string MOMENT = '/^(2\d{3})-(\d{2})-(\d{2})T([01]\d|2[0-3]):[0-5]\d:[0-5]\d(\.\d{1,3})?(Z|[+-](0\d|1[0-4]):[0-5]\d)\z/';

    public function __construct(
        #[Assert\NotBlank]
        #[Assert\Uuid]
        public string $meeting_id,

        #[Assert\Range(min: 1, max: self::MAX_USER_ID)]
        public int $user_id,

        public string $said_at,
    ) {
    }

    public function origin(): TaskOrigin
    {
        return new TaskOrigin(Uuid::fromString($this->meeting_id), userId: $this->user_id, saidAt: new \DateTimeImmutable($this->said_at));
    }

    #[Assert\Callback]
    public function validateSaidAt(ExecutionContextInterface $context): void
    {
        if (1 === preg_match(self::MOMENT, $this->said_at, $parts) && checkdate(month: (int) $parts[2], day: (int) $parts[3], year: (int) $parts[1])) {
            return;
        }

        $context->buildViolation('This value is not a valid moment. Use the YYYY-MM-DDThh:mm:ss.sss format with a time zone.')
            ->atPath('said_at')
            ->addViolation();
    }
}
