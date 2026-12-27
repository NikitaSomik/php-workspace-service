<?php

declare(strict_types=1);

namespace App\Task\Api\Documentation;

use App\AuditLog\Resource\AuditLogResource;
use App\Task\Entity\Task;
use App\Task\Enum\TaskStatus;
use Nelmio\ApiDocBundle\Attribute\Model;
use OpenApi\Attributes as OA;

/** An entry of a task's audit log: a change names one field of the task, with its value before and after. */
#[OA\Schema(
    allOf: [
        new OA\Schema(ref: new Model(type: AuditLogResource::class)),
        new OA\Schema(
            required: ['attributes'],
            properties: [
                new OA\Property(
                    property: 'attributes',
                    required: ['attribute_changes'],
                    properties: [
                        new OA\Property(
                            property: 'attribute_changes',
                            type: 'object',
                            nullable: true,
                            anyOf: [
                                new OA\Schema(required: ['old', 'new'], properties: [new OA\Property(property: 'old', required: [Task::FIELD_TITLE], properties: [new OA\Property(property: Task::FIELD_TITLE, type: 'string')], type: 'object', additionalProperties: false), new OA\Property(property: 'new', required: [Task::FIELD_TITLE], properties: [new OA\Property(property: Task::FIELD_TITLE, type: 'string')], type: 'object', additionalProperties: false)]),
                                new OA\Schema(required: ['old', 'new'], properties: [new OA\Property(property: 'old', required: [Task::FIELD_DESCRIPTION], properties: [new OA\Property(property: Task::FIELD_DESCRIPTION, type: 'string', nullable: true)], type: 'object', additionalProperties: false), new OA\Property(property: 'new', required: [Task::FIELD_DESCRIPTION], properties: [new OA\Property(property: Task::FIELD_DESCRIPTION, type: 'string', nullable: true)], type: 'object', additionalProperties: false)]),
                                new OA\Schema(required: ['old', 'new'], properties: [new OA\Property(property: 'old', required: [Task::FIELD_STATUS], properties: [new OA\Property(property: Task::FIELD_STATUS, ref: new Model(type: TaskStatus::class))], type: 'object', additionalProperties: false), new OA\Property(property: 'new', required: [Task::FIELD_STATUS], properties: [new OA\Property(property: Task::FIELD_STATUS, ref: new Model(type: TaskStatus::class))], type: 'object', additionalProperties: false)]),
                                new OA\Schema(required: ['old', 'new'], properties: [new OA\Property(property: 'old', required: [Task::FIELD_CANCELLATION_REASON], properties: [new OA\Property(property: Task::FIELD_CANCELLATION_REASON, type: 'string', nullable: true)], type: 'object', additionalProperties: false), new OA\Property(property: 'new', required: [Task::FIELD_CANCELLATION_REASON], properties: [new OA\Property(property: Task::FIELD_CANCELLATION_REASON, type: 'string', nullable: true)], type: 'object', additionalProperties: false)]),
                                new OA\Schema(required: ['old', 'new'], properties: [new OA\Property(property: 'old', required: [Task::FIELD_BLOCK_REASON], properties: [new OA\Property(property: Task::FIELD_BLOCK_REASON, type: 'string', nullable: true)], type: 'object', additionalProperties: false), new OA\Property(property: 'new', required: [Task::FIELD_BLOCK_REASON], properties: [new OA\Property(property: Task::FIELD_BLOCK_REASON, type: 'string', nullable: true)], type: 'object', additionalProperties: false)]),
                                new OA\Schema(required: ['old', 'new'], properties: [new OA\Property(property: 'old', required: [Task::FIELD_DUE_DATE], properties: [new OA\Property(property: Task::FIELD_DUE_DATE, type: 'string', format: 'date', nullable: true)], type: 'object', additionalProperties: false), new OA\Property(property: 'new', required: [Task::FIELD_DUE_DATE], properties: [new OA\Property(property: Task::FIELD_DUE_DATE, type: 'string', format: 'date', nullable: true)], type: 'object', additionalProperties: false)]),
                                new OA\Schema(required: ['old', 'new'], properties: [new OA\Property(property: 'old', required: [Task::FIELD_ASSIGNEE_ID], properties: [new OA\Property(property: Task::FIELD_ASSIGNEE_ID, type: 'integer', nullable: true)], type: 'object', additionalProperties: false), new OA\Property(property: 'new', required: [Task::FIELD_ASSIGNEE_ID], properties: [new OA\Property(property: Task::FIELD_ASSIGNEE_ID, type: 'integer', nullable: true)], type: 'object', additionalProperties: false)]),
                            ],
                        ),
                    ],
                    type: 'object',
                ),
            ],
        ),
    ],
)]
final class TaskAuditLogEntrySchema
{
}
