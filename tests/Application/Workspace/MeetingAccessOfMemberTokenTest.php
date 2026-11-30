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
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

final class MeetingAccessOfMemberTokenTest extends ApiTestCase
{
    private const string SERVICE_TOKEN = 'meet-service-token-for-tests';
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
        return $this->withHeader('Authorization', 'Bearer '.self::SERVICE_TOKEN);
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

    private function assertUnauthorizedInJsonApi(Response $response): void
    {
        self::assertResponseStatusCodeSame(401);
        self::assertSame(
            ['jsonapi' => ['version' => '1.1'], 'errors' => [['status' => '401', 'detail' => 'Unauthorized.']]],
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

    #[Test]
    public function theTokenOfAnOwnerShouldGetEveryPermissionAndTheLimitsOfFree(): void
    {
        $response = $this->asMeet()->withMemberToken($this->tokenOf($this->owner))->meetingAccess();

        self::assertResponseStatusCodeSame(200);
        self::assertSame([
            'permissions' => ['view', 'manage_workspace', 'work_on_tasks', 'delete_tasks', 'manage_billing', 'host_meetings'],
            'limits' => ['participants' => 3, 'minutes' => 40],
        ], $this->json($response));
    }

    #[Test]
    public function theTokenOfAViewerShouldOnlyView(): void
    {
        $response = $this->asMeet()->withMemberToken($this->tokenOf($this->viewer))->meetingAccess();

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['view'], $this->json($response)['permissions']);
    }

    #[Test]
    public function theTokenOfSomeoneWhoIsNotAMemberShouldGetNoPermissionsAndNoLimits(): void
    {
        $response = $this->asMeet()->withMemberToken($this->tokenOf(UserFactory::createOne()))->meetingAccess();

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['permissions' => [], 'limits' => null], $this->json($response));
    }

    #[Test]
    public function aWorkspaceThatDoesNotExistShouldAnswerLikeOneTheUserIsNotAMemberOf(): void
    {
        $response = $this->asMeet()->withMemberToken($this->tokenOf($this->owner))->meetingAccessOfWorkspace(Uuid::v7()->toRfc4122());

        self::assertResponseStatusCodeSame(200);
        self::assertSame(['permissions' => [], 'limits' => null], $this->json($response));
    }

    #[Test]
    public function aTokenLoggedOutShouldBeRefused(): void
    {
        $token = $this->tokenOf($this->owner);
        $this->setCookie('access_token', $token);
        $this->post($this->route('api_auth_logout'));
        self::assertResponseStatusCodeSame(204);
        $this->clearCookies();

        $response = $this->asMeet()->withMemberToken($token)->meetingAccess();

        $this->assertUnauthorizedInJsonApi($response);
    }

    #[Test]
    public function aTokenLoggedOutShouldNotStopAnotherTokenOfTheSameUser(): void
    {
        $loggedOut = $this->tokenOf($this->owner);
        $this->setCookie('access_token', $loggedOut);
        $this->post($this->route('api_auth_logout'));
        $this->clearCookies();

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

        $this->assertUnauthorizedInJsonApi($response);
    }

    #[Test]
    public function aTokenWithAForeignSignatureShouldBeRefused(): void
    {
        [$header, $payload] = explode('.', $this->tokenOf($this->owner));
        [, , $signatureOfAnotherToken] = explode('.', $this->tokenOf($this->viewer));

        $response = $this->asMeet()->withMemberToken(implode('.', [$header, $payload, $signatureOfAnotherToken]))->meetingAccess();

        $this->assertUnauthorizedInJsonApi($response);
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

        $this->assertUnauthorizedInJsonApi($response);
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

        $this->assertUnauthorizedInJsonApi($response);
    }

    #[Test]
    public function somethingThatIsNotATokenShouldBeRefused(): void
    {
        $response = $this->asMeet()->withMemberToken('not-a-jwt')->meetingAccess();

        $this->assertUnauthorizedInJsonApi($response);
    }

    #[Test]
    public function aCallWithoutTheMemberTokenShouldBeRefused(): void
    {
        $response = $this->asMeet()->meetingAccess();

        $this->assertUnauthorizedInJsonApi($response);
    }

    #[Test]
    public function aCallWithoutTheServiceTokenShouldBeRefusedWhateverTheMemberToken(): void
    {
        $response = $this->withMemberToken($this->tokenOf($this->owner))->meetingAccess();

        $this->assertUnauthorizedInJsonApi($response);
    }

    #[Test]
    public function aCallWithAWrongServiceTokenShouldBeRefusedWhateverTheMemberToken(): void
    {
        $response = $this->withHeader('Authorization', 'Bearer not-the-service-token')
            ->withMemberToken($this->tokenOf($this->owner))
            ->meetingAccess();

        $this->assertUnauthorizedInJsonApi($response);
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

        $this->assertUnauthorizedInJsonApi($response);
    }

    #[Test]
    public function anIdThatIsNotOneShouldBeNotFound(): void
    {
        $this->asMeet()->withMemberToken($this->tokenOf($this->owner))->meetingAccessOfWorkspace('not-a-uuid');

        self::assertResponseStatusCodeSame(404);
    }

    #[Test]
    public function aRefusedTokenShouldBeLoggedWithTheCallerAndWithoutTheToken(): void
    {
        $token = $this->tokenOf($this->owner);
        $this->setCookie('access_token', $token);
        $this->post($this->route('api_auth_logout'));
        $this->clearCookies();

        $this->asMeet()->withMemberToken($token)->meetingAccess();

        $refusals = array_values(array_filter(
            $this->logRecords(),
            static fn (LogRecord $record): bool => str_contains($record->message, 'Member access token refused.'),
        ));
        self::assertCount(1, $refusals);
        self::assertSame(Level::Warning, $refusals[0]->level);
        self::assertSame('meet', $refusals[0]->extra['caller']);
        foreach ($this->logRecords() as $record) {
            self::assertStringNotContainsString($token, json_encode([$record->message, $record->context, $record->extra], \JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString(self::SERVICE_TOKEN, json_encode([$record->message, $record->context, $record->extra], \JSON_THROW_ON_ERROR));
        }
    }
}
