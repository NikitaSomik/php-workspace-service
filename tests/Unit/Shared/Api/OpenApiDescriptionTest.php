<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Api;

use App\Tests\Support\OpenApiDescription;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class OpenApiDescriptionTest extends TestCase
{
    /** Every other member of an answer is always there: a client may read it without a check. */
    private const array SOMETIMES_ABSENT = [
        'InvitationByLinkResource.attributes.inviter_name',
        'InvitationResource.attributes.inviter_name',
        'MemberResource.attributes.email',
        'MemberResource.attributes.name',
        'POST /api/v1/workspaces/{id}/invitations 403.errors.code',
        'POST /api/v1/workspaces/{id}/invitations 403.errors.meta',
        'POST /api/v1/workspaces/{id}/invitations 403.errors.meta.next_plan',
        'POST /api/v1/workspaces/{id}/invitations 403.errors.title',
        'POST /api/v1/workspaces/{id}/invitations/{invitationId}/send-again 403.errors.code',
        'POST /api/v1/workspaces/{id}/invitations/{invitationId}/send-again 403.errors.meta',
        'POST /api/v1/workspaces/{id}/invitations/{invitationId}/send-again 403.errors.meta.next_plan',
        'POST /api/v1/workspaces/{id}/invitations/{invitationId}/send-again 403.errors.title',
        'TaskResource.links.block',
        'TaskResource.links.cancel',
        'TaskResource.links.complete',
        'TaskResource.links.request_changes',
        'TaskResource.links.start',
        'TaskResource.links.submit_for_review',
        'TaskResource.links.unblock',
        'ValidationError.errors.source',
        'ValidationError.errors.source.header',
        'ValidationError.errors.source.parameter',
        'ValidationError.errors.source.pointer',
    ];

    #[Test]
    public function answersShouldNameTheMembersTheyAlwaysCarry(): void
    {
        self::assertEqualsCanonicalizing(self::SOMETIMES_ABSENT, OpenApiDescription::committed()->membersAnAnswerMayLack());
    }

    #[Test]
    public function answerWithoutARequiredMemberShouldBeAViolation(): void
    {
        $violations = OpenApiDescription::committed()->violationsOf('GET', '/api/v1/profile', 200, '{"jsonapi": {"version": "1.1"}, "data": {"type": "users", "id": "1", "attributes": {"name": "Anna", "created_at": "2026-12-26T14:00:00+00:00"}}}');

        self::assertSame(['data.attributes.email: The property email is required'], $violations);
    }

    #[Test]
    public function answerWithEveryRequiredMemberShouldHaveNoViolation(): void
    {
        $violations = OpenApiDescription::committed()->violationsOf('GET', '/api/v1/profile', 200, '{"jsonapi": {"version": "1.1"}, "data": {"type": "users", "id": "1", "attributes": {"name": "Anna", "email": "MÜLLER@example.com", "created_at": "2026-12-26T14:00:00+00:00"}}}');

        self::assertSame([], $violations);
    }
}
