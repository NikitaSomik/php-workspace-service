<?php

declare(strict_types=1);

namespace App\Tests\Application\Workspace;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Tests\ApiTestCase;
use App\Tests\Support\TestJwtKeys;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\WorkspaceRole;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Hmac\Sha256 as HmacSha256;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Monolog\Formatter\LineFormatter;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class MeetingAccessOfMemberTokenTest extends ApiTestCase
{
    private const string MEET_SERVICE_TOKEN = 'meet-service-token-for-tests';
    private const string TRANSCRIPT_SERVICE_TOKEN = 'transcript-service-token-for-tests';
    private const string MEMBER_ACCESS_TOKEN_HEADER = 'Member-Access-Token';

    private User $owner;
    private User $viewer;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = UserFactory::createOne();
        $this->viewer = UserFactory::createOne();
        $this->workspace = WorkspaceFactory::new()
            ->withMembers([[$this->viewer, WorkspaceRole::VIEWER]])
            ->create(['owner' => $this->owner]);
    }

    private function asMeet(): static
    {
        return $this->withServiceToken(self::MEET_SERVICE_TOKEN);
    }

    private function withServiceToken(string $serviceToken): static
    {
        return $this->withHeader('Authorization', 'Bearer '.$serviceToken);
    }

    private function withMemberToken(string $accessToken): static
    {
        return $this->withHeader(self::MEMBER_ACCESS_TOKEN_HEADER, $accessToken);
    }

    private function tokenOf(User $user): string
    {
        return static::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
    }

    private function meetingAccessOfWorkspace(string $workspaceId): Response
    {
        return $this->get(sprintf('/internal/v1/workspaces/%s/meeting-access', $workspaceId));
    }

    private function meetingAccess(): Response
    {
        return $this->meetingAccessOfWorkspace($this->workspace->getId()->toRfc4122());
    }

    /** Meet answers 503 to this one: its own token, not the member's, was refused. */
    private function assertServiceTokenRefused(Response $response): void
    {
        self::assertResponseStatusCodeSame(401);
        self::assertSame(
            ['jsonapi' => ['version' => '1.1'], 'errors' => [['status' => '401', 'detail' => 'Unauthorized.']]],
            $this->json($response),
        );
    }

    /** Meet passes this one on to the member as their 401. */
    private function assertMemberTokenRefused(Response $response): void
    {
        self::assertResponseStatusCodeSame(401);
        self::assertSame(
            ['jsonapi' => ['version' => '1.1'], 'errors' => [[
                'status' => '401',
                'detail' => 'Member access token refused.',
                'code' => 'member_access_token_refused',
                'title' => 'Member access token refused',
            ]]],
            $this->json($response),
        );
    }

    /** @return list<LogRecord> */
    private function logRecords(): array
    {
        /** @var TestHandler $logs */
        $logs = static::getContainer()->get('monolog.handler.test_records');

        return $logs->getRecords();
    }

    /** @return list<LogRecord> */
    private function rejections(): array
    {
        return array_values(array_filter(
            $this->logRecords(),
            static fn (LogRecord $record): bool => 'security' === $record->channel && 'Access token rejected.' === $record->message && Level::Warning === $record->level,
        ));
    }

    private function assertRejectedBecause(string $reason, string $caller): void
    {
        $rejections = $this->rejections();

        self::assertCount(1, $rejections);
        self::assertSame($reason, $rejections[0]->context['reason']);
        self::assertSame($caller, $rejections[0]->extra['caller']);
    }

    private function logOut(string $accessToken): void
    {
        $this->setCookie('access_token', $accessToken);
        $this->post($this->route('api_auth_logout'));
        self::assertResponseStatusCodeSame(204);
        $this->clearCookies();
    }

    #[Test]
    #[TestWith([self::MEET_SERVICE_TOKEN])]
    #[TestWith([self::TRANSCRIPT_SERVICE_TOKEN])]
    public function theTokenOfAnOwnerShouldGetEveryPermissionAndTheLimitsOfFree(string $serviceToken): void
    {
        $response = $this->withServiceToken($serviceToken)->withMemberToken($this->tokenOf($this->owner))->meetingAccess();

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'permissions' => ['view', 'manage_workspace', 'work_on_tasks', 'delete_tasks', 'manage_billing', 'host_meetings'],
            'limits' => ['participants' => 3, 'minutes' => 40],
        ], $this->json($response));
    }

    #[Test]
    public function aServiceTokenWithACharacterChangedShouldBeRefused(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer '.substr(self::TRANSCRIPT_SERVICE_TOKEN, 0, -1).'X')
            ->withMemberToken($this->tokenOf($this->owner))
            ->meetingAccess();

        $this->assertServiceTokenRefused($response);
    }

    #[Test]
    public function theTokenOfAViewerShouldOnlyView(): void
    {
        $response = $this->asMeet()->withMemberToken($this->tokenOf($this->viewer))->meetingAccess();

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['view'], $this->json($response)['permissions']);
    }

    #[Test]
    #[TestWith([self::MEET_SERVICE_TOKEN])]
    #[TestWith([self::TRANSCRIPT_SERVICE_TOKEN])]
    public function theTokenOfSomeoneWhoIsNotAMemberShouldGetNoPermissionsAndNoLimits(string $serviceToken): void
    {
        $response = $this->withServiceToken($serviceToken)->withMemberToken($this->tokenOf(UserFactory::createOne()))->meetingAccess();

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['permissions' => [], 'limits' => null], $this->json($response));
    }

    #[Test]
    #[TestWith([self::MEET_SERVICE_TOKEN])]
    #[TestWith([self::TRANSCRIPT_SERVICE_TOKEN])]
    public function aWorkspaceThatDoesNotExistShouldAnswerLikeOneTheUserIsNotAMemberOf(string $serviceToken): void
    {
        $response = $this->withServiceToken($serviceToken)->withMemberToken($this->tokenOf($this->owner))->meetingAccessOfWorkspace(Uuid::v7()->toRfc4122());

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['permissions' => [], 'limits' => null], $this->json($response));
    }

    #[Test]
    public function aTokenLoggedOutShouldBeRefused(): void
    {
        $token = $this->tokenOf($this->owner);
        $this->logOut($token);

        $response = $this->asMeet()->withMemberToken($token)->meetingAccess();

        $this->assertMemberTokenRefused($response);
    }

    #[Test]
    public function aTokenLoggedOutShouldNotStopAnotherTokenOfTheSameUser(): void
    {
        $this->logOut($this->tokenOf($this->owner));

        $response = $this->asMeet()->withMemberToken($this->tokenOf($this->owner))->meetingAccess();

        self::assertResponseStatusCodeSame(200);
    }

    #[Test]
    public function anExpiredTokenShouldBeRefused(): void
    {
        $expired = static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'sub' => (string) $this->owner->getId(),
            'jti' => 'expired-token',
            'iat' => time() - 120,
            'exp' => time() - 60,
        ]);

        $response = $this->asMeet()->withMemberToken($expired)->meetingAccess();

        $this->assertMemberTokenRefused($response);
    }

    #[Test]
    public function aTokenWithAForeignSignatureShouldBeRefused(): void
    {
        [$header, $payload] = explode('.', $this->tokenOf($this->owner));
        [, , $signatureOfAnotherToken] = explode('.', $this->tokenOf($this->viewer));

        $response = $this->asMeet()->withMemberToken(implode('.', [$header, $payload, $signatureOfAnotherToken]))->meetingAccess();

        $this->assertMemberTokenRefused($response);
    }

    #[Test]
    public function aTokenSignedWithHs256UsingThePublicKeyAsTheSecretShouldBeRefused(): void
    {
        $jwt = Configuration::forSymmetricSigner(new HmacSha256(), InMemory::file(TestJwtKeys::publicKeyPath()));
        $now = new \DateTimeImmutable();
        $token = $jwt->builder()
            ->identifiedBy('hs256-token')
            ->relatedTo((string) $this->owner->getId())
            ->issuedAt($now)
            ->expiresAt($now->modify('+10 minutes'))
            ->getToken($jwt->signer(), $jwt->signingKey())
            ->toString();

        $response = $this->asMeet()->withMemberToken($token)->meetingAccess();

        $this->assertMemberTokenRefused($response);
    }

    #[Test]
    public function aTokenWithoutAnIdShouldBeRefusedBecauseALogoutCouldNotBlockIt(): void
    {
        $withoutId = static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'sub' => (string) $this->owner->getId(),
            'iat' => time(),
            'exp' => time() + 600,
        ]);

        $response = $this->asMeet()->withMemberToken($withoutId)->meetingAccess();

        $this->assertMemberTokenRefused($response);
    }

    #[Test]
    public function somethingThatIsNotATokenShouldBeRefused(): void
    {
        $response = $this->asMeet()->withMemberToken('not-a-jwt')->meetingAccess();

        $this->assertMemberTokenRefused($response);
    }

    #[Test]
    public function aCallWithoutTheMemberTokenShouldBeRefused(): void
    {
        $response = $this->asMeet()->meetingAccess();

        $this->assertMemberTokenRefused($response);
    }

    #[Test]
    public function aCallWithoutTheServiceTokenShouldBeRefusedWhateverTheMemberToken(): void
    {
        $response = $this->withMemberToken($this->tokenOf($this->owner))->meetingAccess();

        $this->assertServiceTokenRefused($response);
    }

    #[Test]
    public function aCallWithAWrongServiceTokenShouldBeRefusedWhateverTheMemberToken(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer not-the-service-token')
            ->withMemberToken($this->tokenOf($this->owner))
            ->meetingAccess();

        $this->assertServiceTokenRefused($response);
    }

    #[Test]
    public function theCookieOfAUserShouldNotOpenTheInternalEndpoint(): void
    {
        $this->actingAs($this->owner)->meetingAccess();

        self::assertResponseStatusCodeSame(401);
    }

    #[Test]
    public function theCookieOfAUserShouldNotStandInForTheMemberToken(): void
    {
        $response = $this->actingAs($this->owner)->asMeet()->meetingAccess();

        $this->assertMemberTokenRefused($response);
    }

    #[Test]
    public function anIdThatIsNotOneShouldBeNotFound(): void
    {
        $this->asMeet()->withMemberToken($this->tokenOf($this->owner))->meetingAccessOfWorkspace('not-a-uuid');

        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    #[TestWith([self::MEET_SERVICE_TOKEN, 'meet'])]
    #[TestWith([self::TRANSCRIPT_SERVICE_TOKEN, 'transcript'])]
    public function aTokenLoggedOutShouldBeLoggedAsRevokedWithTheCaller(string $serviceToken, string $caller): void
    {
        $token = $this->tokenOf($this->owner);
        $this->logOut($token);

        $this->withServiceToken($serviceToken)->withMemberToken($token)->meetingAccess();

        $this->assertRejectedBecause('revoked', caller: $caller);
    }

    #[Test]
    public function aTokenWithAForeignSignatureShouldBeLoggedAsBadlySigned(): void
    {
        [$header, $payload] = explode('.', $this->tokenOf($this->owner));
        [, , $signatureOfAnotherToken] = explode('.', $this->tokenOf($this->viewer));

        $this->asMeet()->withMemberToken(implode('.', [$header, $payload, $signatureOfAnotherToken]))->meetingAccess();

        $this->assertRejectedBecause('bad_signature', caller: 'meet');
    }

    #[Test]
    public function aTokenWithoutAnIdShouldBeLoggedAsAnInvalidPayload(): void
    {
        $this->asMeet()->withMemberToken(static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'sub' => (string) $this->owner->getId(),
            'iat' => time(),
            'exp' => time() + 600,
        ]))->meetingAccess();

        $this->assertRejectedBecause('invalid_payload', caller: 'meet');
    }

    #[Test]
    public function anExpiredTokenShouldNotBeLoggedAsRejected(): void
    {
        $this->asMeet()->withMemberToken(static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'sub' => (string) $this->owner->getId(),
            'jti' => 'expired-token',
            'iat' => time() - 120,
            'exp' => time() - 60,
        ]))->meetingAccess();

        self::assertSame([], $this->rejections());
    }

    #[Test]
    #[TestWith([self::MEET_SERVICE_TOKEN])]
    #[TestWith([self::TRANSCRIPT_SERVICE_TOKEN])]
    public function noLogOfAnInternalCallShouldHoldEitherToken(string $serviceToken): void
    {
        $token = $this->tokenOf($this->owner);
        $this->logOut($token);

        $this->withServiceToken($serviceToken)->withMemberToken($token)->meetingAccess();

        $formatter = new LineFormatter(allowInlineLineBreaks: true, includeStacktraces: true);
        self::assertNotSame([], $this->logRecords());
        foreach ($this->logRecords() as $record) {
            $formatted = $formatter->format($record);
            self::assertStringNotContainsString($token, $formatted);
            self::assertStringNotContainsString($serviceToken, $formatted);
        }
    }

    #[Test]
    public function aLogOfThePublicApiShouldNameNoCaller(): void
    {
        $this->setCookie('access_token', 'not-a-jwt');
        $this->get($this->route('api_profile_me'));
        self::assertResponseStatusCodeSame(401);

        $rejections = $this->rejections();
        self::assertCount(1, $rejections);
        self::assertArrayNotHasKey('caller', $rejections[0]->extra);
    }
}
