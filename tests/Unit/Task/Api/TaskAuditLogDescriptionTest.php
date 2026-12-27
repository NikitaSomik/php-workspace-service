<?php

declare(strict_types=1);

namespace App\Tests\Unit\Task\Api;

use App\Task\AuditLog\TaskState;
use App\Task\Enum\TaskStatus;
use App\Tests\Support\OpenApiDescription;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class TaskAuditLogDescriptionTest extends TestCase
{
    private const string AUDIT_LOG = '/api/v1/tasks/0195a6b4-6f15-7d4b-b2c1-05b2a3d6e7f8/audit-logs';

    /** @return list<string> */
    private static function violationsOfAuditLogWith(mixed $attributeChanges): array
    {
        $answer = [
            'jsonapi' => ['version' => '1.1'],
            'links' => ['self' => self::AUDIT_LOG],
            'data' => [[
                'type' => 'audit_logs',
                'id' => '1',
                'attributes' => [
                    'action' => 'updated',
                    'message' => 'Updated task title for "Buy almond milk"',
                    'attribute_changes' => $attributeChanges,
                    'metadata' => null,
                    'created_at' => '2026-12-27T21:00:00+00:00',
                ],
                'relationships' => [
                    'user' => ['data' => ['type' => 'users', 'id' => '7']],
                    'entity' => ['data' => ['type' => 'tasks', 'id' => '0195a6b4-6f15-7d4b-b2c1-05b2a3d6e7f8']],
                ],
            ]],
        ];

        return OpenApiDescription::committed()->violationsOf('GET', self::AUDIT_LOG, 200, json_encode($answer, \JSON_THROW_ON_ERROR));
    }

    private static function state(string $title, TaskStatus $status, ?int $assigneeId): TaskState
    {
        return new TaskState(
            title: $title,
            description: 'Two litres from Müller',
            status: $status,
            cancellationReason: 'Outdated',
            blockReason: 'Waiting for access',
            dueDate: '2026-12-31',
            assigneeId: $assigneeId,
        );
    }

    #[Test]
    public function auditLogShouldDescribeExactlyTheFieldsOfATask(): void
    {
        $document = json_decode((string) file_get_contents(__DIR__.'/../../../../docs/openapi.json'), true, flags: \JSON_THROW_ON_ERROR);
        $changes = $document['components']['schemas']['TaskAuditLogEntrySchema']['allOf'][1]['properties']['attributes']['properties']['attribute_changes']['anyOf'];
        $described = array_merge(...array_map(static fn (array $change): array => array_keys($change['properties']['old']['properties']), $changes));

        self::assertEqualsCanonicalizing(array_keys(self::state('Buy milk', TaskStatus::TODO, null)->toArray()), $described);
    }

    #[Test]
    public function auditLogWithAChangeOfAnyFieldOfATaskShouldHaveNoViolation(): void
    {
        $before = self::state('Buy milk', TaskStatus::TODO, null)->toArray();
        $after = self::state('Buy almond milk', TaskStatus::BLOCKED, 7)->toArray();

        foreach (array_keys($before) as $field) {
            self::assertSame([], self::violationsOfAuditLogWith(['old' => [$field => $before[$field]], 'new' => [$field => $after[$field]]]), $field);
        }
    }

    #[Test]
    public function auditLogWithoutChangedFieldsShouldHaveNoViolation(): void
    {
        self::assertSame([], self::violationsOfAuditLogWith(null));
    }

    /** @param array<string, mixed> $attributeChanges */
    #[Test]
    #[TestWith([['old' => ['title' => 7], 'new' => ['title' => 'Buy milk']]], 'a number for a text field')]
    #[TestWith([['old' => ['assignee_id' => null], 'new' => ['assignee_id' => '7']]], 'text for the assignee')]
    #[TestWith([['old' => ['priority' => null], 'new' => ['priority' => 'high']]], 'a field a task does not have')]
    #[TestWith([['old' => ['title' => 'Buy milk'], 'new' => ['status' => 'todo']]], 'two different fields')]
    #[TestWith([['old' => ['title' => null], 'new' => ['title' => 'Buy milk']]], 'no title')]
    #[TestWith([['old' => ['status' => 'todo'], 'new' => ['status' => 'paused']]], 'a status a task cannot have')]
    public function auditLogThatATaskCannotHaveShouldBeAViolation(array $attributeChanges): void
    {
        self::assertNotSame([], self::violationsOfAuditLogWith($attributeChanges));
    }
}
