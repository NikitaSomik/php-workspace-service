<?php

declare(strict_types=1);

namespace App\Task\Query\Specification;

use App\Shared\Persistence\Doctrine\QueryBuilderSpecification;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

final readonly class TaskMeetingSpecification implements QueryBuilderSpecification
{
    public function __construct(
        private ?Uuid $meetingId,
    ) {
    }

    public function apply(QueryBuilder $queryBuilder): void
    {
        if (null === $this->meetingId) {
            return;
        }

        $queryBuilder
            ->andWhere('t.originMeetingId = :meeting_id')
            ->setParameter('meeting_id', $this->meetingId, UuidType::NAME);
    }
}
