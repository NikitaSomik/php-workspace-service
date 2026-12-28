<?php

declare(strict_types=1);

namespace App\Tests\Unit\Workspace\Api;

use App\Tests\Support\OpenApiDescription;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class RefusalsDescriptionTest extends TestCase
{
    private const string WORKSPACE = '/api/v1/workspaces/0195a6b4-6f15-7d4b-b2c1-05b2a3d6e7f8';
    private const string INVITATIONS = self::WORKSPACE.'/invitations';
    private const string INVITATION = self::INVITATIONS.'/0195a6b4-6f15-7d4b-b2c1-05b2a3d6e7f9';
    private const string SEND_AGAIN = self::INVITATION.'/send-again';
    private const string MEMBER = self::WORKSPACE.'/members/7';
    private const string LEAVE = self::WORKSPACE.'/leave';
    private const string ACCEPT = '/api/v1/invitations/accept';

    /**
     * @param array<string, mixed> $facts what the error says besides its status and detail
     *
     * @return list<string>
     */
    private static function violationsOfRefusal(string $method, string $path, int $status, array $facts): array
    {
        $answer = ['jsonapi' => ['version' => '1.1'], 'errors' => [['status' => (string) $status, 'detail' => 'Refused.', ...$facts]]];

        return OpenApiDescription::committed()->violationsOf($method, $path, $status, json_encode($answer, \JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[TestWith(['POST', self::INVITATIONS, 403, 'plan_limit_exceeded'])]
    #[TestWith(['POST', self::INVITATIONS, 409, 'already_member'])]
    #[TestWith(['POST', self::INVITATIONS, 409, 'already_invited'])]
    #[TestWith(['POST', self::INVITATIONS, 429, 'invitation_emails_exhausted'])]
    #[TestWith(['POST', self::INVITATIONS, 429, 'unanswered_invitations'])]
    #[TestWith(['POST', self::SEND_AGAIN, 403, 'plan_limit_exceeded'])]
    #[TestWith(['POST', self::SEND_AGAIN, 429, 'invitation_emails_exhausted'])]
    #[TestWith(['POST', self::SEND_AGAIN, 429, 'unanswered_invitations'])]
    #[TestWith(['POST', self::ACCEPT, 403, 'invitation_for_another_email'])]
    #[TestWith(['POST', self::ACCEPT, 403, 'plan_limit_exceeded'])]
    #[TestWith(['PUT', self::MEMBER, 409, 'last_owner'])]
    #[TestWith(['POST', self::LEAVE, 409, 'last_owner'])]
    #[TestWith(['DELETE', self::MEMBER, 409, 'cannot_remove_yourself'])]
    public function refusalShouldBeDescribedWithItsCodes(string $method, string $path, int $status, string $code): void
    {
        self::assertSame([], self::violationsOfRefusal($method, $path, $status, ['code' => $code, 'title' => 'Refused']));
        self::assertNotSame([], self::violationsOfRefusal($method, $path, $status, ['code' => 'unheard_of', 'title' => 'Refused']));
    }

    #[Test]
    #[TestWith(['POST', self::INVITATIONS, 409])]
    #[TestWith(['POST', self::INVITATIONS, 429])]
    #[TestWith(['POST', self::SEND_AGAIN, 429])]
    #[TestWith(['POST', self::ACCEPT, 403])]
    #[TestWith(['PUT', self::MEMBER, 409])]
    #[TestWith(['POST', self::LEAVE, 409])]
    #[TestWith(['DELETE', self::MEMBER, 409])]
    public function refusalThatAlwaysHasACodeShouldNotComeWithoutOne(string $method, string $path, int $status): void
    {
        self::assertNotSame([], self::violationsOfRefusal($method, $path, $status, []));
    }

    #[Test]
    #[TestWith(['GET', self::INVITATIONS])]
    #[TestWith(['POST', self::INVITATIONS])]
    #[TestWith(['POST', self::SEND_AGAIN])]
    #[TestWith(['DELETE', self::INVITATION])]
    #[TestWith(['PUT', self::MEMBER])]
    #[TestWith(['DELETE', self::MEMBER])]
    public function refusalOfAMemberWhoIsNotAnOwnerShouldBeDescribedWithoutACode(string $method, string $path): void
    {
        self::assertSame([], self::violationsOfRefusal($method, $path, 403, []));
        self::assertNotSame([], OpenApiDescription::committed()->violationsOf($method, $path, 403, '{"errors": []}'));
        self::assertNotSame([], OpenApiDescription::committed()->violationsOf($method, $path, 403, '{"jsonapi": {"version": "1.1"}, "errors": [{"detail": "Forbidden."}]}'));
    }

    #[Test]
    #[TestWith([self::INVITATIONS])]
    #[TestWith([self::SEND_AGAIN])]
    public function fullPlanShouldBeDescribedWithItsPlaces(string $path): void
    {
        $refusal = ['code' => 'plan_limit_exceeded', 'title' => 'Member limit reached'];
        $places = ['plan' => 'free', 'limit' => 3, 'used' => 3, 'members' => 1, 'invitations' => 2];

        self::assertSame([], self::violationsOfRefusal('POST', $path, 403, [...$refusal, 'meta' => $places]));
        self::assertSame([], self::violationsOfRefusal('POST', $path, 403, [...$refusal, 'meta' => [...$places, 'next_plan' => 'team']]));

        foreach (array_keys($places) as $fact) {
            self::assertNotSame([], self::violationsOfRefusal('POST', $path, 403, [...$refusal, 'meta' => array_diff_key($places, [$fact => true])]), $fact);
        }
    }
}
