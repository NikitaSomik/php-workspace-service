<?php

declare(strict_types=1);

namespace App\Tests\Application\Workspace;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Tests\ApiTestCase;
use App\Workspace\Contract\WorkspacePermission;
use App\Workspace\Entity\Workspace;
use JsonSchema\Validator;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Uid\Uuid;

/**
 * Pins what Meet's and Transcript's fakes answer with: each answer of the meeting-access
 * endpoint against the sample they copy, and each sample against its schema (ADR 0050).
 */
final class MeetingAccessWireFormTest extends ApiTestCase
{
    private const string MESSAGES = __DIR__.'/../../../docs/messages/';
    private const string MEET_SERVICE_TOKEN = 'meet-service-token-for-tests';

    private User $owner;
    private Workspace $workspace;
    private string $limitModeBefore;

    protected function setUp(): void
    {
        parent::setUp();
        $this->limitModeBefore = $_SERVER['BILLING_LIMITS'];
        $this->owner = UserFactory::createOne();
        $this->workspace = WorkspaceFactory::createOne(['owner' => $this->owner]);
    }

    protected function tearDown(): void
    {
        $_SERVER['BILLING_LIMITS'] = $_ENV['BILLING_LIMITS'] = $this->limitModeBefore;
        parent::tearDown();
    }

    /** @return iterable<string, array{string}> */
    public static function samples(): iterable
    {
        yield 'a member' => ['workspace.meeting_access.member'];
        yield 'a member without limits' => ['workspace.meeting_access.member_without_limits'];
        yield 'someone who is not a member' => ['workspace.meeting_access.not_a_member'];
        yield 'the member\'s token refused' => ['workspace.meeting_access.members_token_refused'];
        yield 'the service token refused' => ['workspace.meeting_access.service_token_refused'];
    }

    /** @return iterable<string, array{string}> */
    public static function refusals(): iterable
    {
        yield 'the member\'s token refused' => ['workspace.meeting_access.members_token_refused'];
        yield 'the service token refused' => ['workspace.meeting_access.service_token_refused'];
    }

    /** @return iterable<string, list<string>> */
    public static function requiredFields(): iterable
    {
        foreach (['workspace.meeting_access.member', 'workspace.meeting_access.member_without_limits', 'workspace.meeting_access.not_a_member'] as $name) {
            yield $name.': permissions' => [$name, 'permissions'];
            yield $name.': limits' => [$name, 'limits'];
        }
        yield 'a member: limits.participants' => ['workspace.meeting_access.member', 'limits', 'participants'];
        yield 'a member: limits.minutes' => ['workspace.meeting_access.member', 'limits', 'minutes'];
        foreach (['workspace.meeting_access.members_token_refused', 'workspace.meeting_access.service_token_refused'] as $name) {
            yield $name.': jsonapi' => [$name, 'jsonapi'];
            yield $name.': jsonapi.version' => [$name, 'jsonapi', 'version'];
            yield $name.': errors' => [$name, 'errors'];
            yield $name.': errors.0.status' => [$name, 'errors', '0', 'status'];
            yield $name.': errors.0.detail' => [$name, 'errors', '0', 'detail'];
        }
    }

    /**
     * @param array<array-key, mixed> $body
     *
     * @return array<array-key, mixed>
     */
    private static function without(array $body, string $key, string ...$deeper): array
    {
        self::assertArrayHasKey($key, $body);
        if ([] === $deeper) {
            unset($body[$key]);

            return $body;
        }
        self::assertIsArray($body[$key]);
        $body[$key] = self::without($body[$key], ...$deeper);

        return $body;
    }

    /** @return array{status: int, body: array<string, mixed>} */
    private static function sample(string $name): array
    {
        $sample = json_decode((string) file_get_contents(self::MESSAGES.$name.'.sample.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($sample);
        self::assertSame(['status', 'body'], array_keys($sample));
        self::assertIsInt($sample['status']);
        self::assertIsArray($sample['body']);

        return $sample;
    }

    /** @param array<string, mixed> $body */
    private static function errorsAgainstTheSchemaOfItsStatus(int $status, array $body): array
    {
        $schema = match ($status) {
            200 => 'workspace.meeting_access',
            401 => 'workspace.meeting_access.refused',
        };
        $validator = new Validator();
        $data = json_decode((string) json_encode($body, \JSON_THROW_ON_ERROR), flags: \JSON_THROW_ON_ERROR);
        $validator->validate($data, (object) ['$ref' => 'file://'.realpath(self::MESSAGES.$schema.'.schema.json')]);

        return $validator->getErrors();
    }

    private function assertAnsweredAsItsSample(string $name, Response $response): void
    {
        $sample = self::sample($name);

        self::assertSame($sample['status'], $response->getStatusCode());
        self::assertSame($sample['body'], $this->json($response));
    }

    private function tokenOf(User $user): string
    {
        return static::getContainer()->get(JWTTokenManagerInterface::class)->create($user);
    }

    private function meetingAccessOf(string $workspaceId, string $serviceToken, string $memberToken): Response
    {
        return $this
            ->withHeader('Authorization', 'Bearer '.$serviceToken)
            ->withHeader('Member-Access-Token', $memberToken)
            ->get(sprintf('/internal/v1/workspaces/%s/meeting-access', $workspaceId));
    }

    private function meetingAccessOfTheWorkspace(string $memberToken): Response
    {
        return $this->meetingAccessOf($this->workspace->getId()->toRfc4122(), self::MEET_SERVICE_TOKEN, $memberToken);
    }

    #[Test]
    public function anOwnerOnTheFreePlanShouldBeAnsweredAsTheSampleOfAMember(): void
    {
        $response = $this->meetingAccessOfTheWorkspace($this->tokenOf($this->owner));

        $this->assertAnsweredAsItsSample('workspace.meeting_access.member', $response);
    }

    #[Test]
    public function anOwnerWhileTheLimitsAreSwitchedOffShouldBeAnsweredAsTheSampleOfAMemberWithoutLimits(): void
    {
        $_SERVER['BILLING_LIMITS'] = $_ENV['BILLING_LIMITS'] = 'off';

        $response = $this->meetingAccessOfTheWorkspace($this->tokenOf($this->owner));

        $this->assertAnsweredAsItsSample('workspace.meeting_access.member_without_limits', $response);
    }

    #[Test]
    public function someoneWhoIsNotAMemberShouldBeAnsweredAsTheSampleOfNotAMember(): void
    {
        $response = $this->meetingAccessOfTheWorkspace($this->tokenOf(UserFactory::createOne()));

        $this->assertAnsweredAsItsSample('workspace.meeting_access.not_a_member', $response);
    }

    #[Test]
    public function aWorkspaceThatDoesNotExistShouldBeAnsweredAsTheSampleOfNotAMember(): void
    {
        $response = $this->meetingAccessOf(Uuid::v7()->toRfc4122(), self::MEET_SERVICE_TOKEN, $this->tokenOf($this->owner));

        $this->assertAnsweredAsItsSample('workspace.meeting_access.not_a_member', $response);
    }

    #[Test]
    public function aTokenLoggedOutShouldBeAnsweredAsTheSampleOfTheMembersTokenRefused(): void
    {
        $token = $this->tokenOf($this->owner);
        $this->setCookie('access_token', $token);
        $this->post($this->route('api_auth_logout'));
        self::assertResponseStatusCodeSame(204);
        $this->clearCookies();

        $response = $this->meetingAccessOfTheWorkspace($token);

        $this->assertAnsweredAsItsSample('workspace.meeting_access.members_token_refused', $response);
    }

    #[Test]
    public function aServiceTokenTheMonolithDoesNotHoldShouldBeAnsweredAsTheSampleOfTheServiceTokenRefused(): void
    {
        $response = $this->meetingAccessOf($this->workspace->getId()->toRfc4122(), 'not-a-service-token', $this->tokenOf($this->owner));

        $this->assertAnsweredAsItsSample('workspace.meeting_access.service_token_refused', $response);
    }

    #[Test]
    #[DataProvider('samples')]
    public function aSampleShouldMatchTheSchemaOfItsStatus(string $name): void
    {
        $sample = self::sample($name);

        self::assertSame([], self::errorsAgainstTheSchemaOfItsStatus($sample['status'], $sample['body']));
    }

    #[Test]
    #[DataProvider('requiredFields')]
    public function aBodyMissingARequiredFieldShouldNotMatchTheSchemaOfItsStatus(string $name, string ...$path): void
    {
        $sample = self::sample($name);

        self::assertNotSame([], self::errorsAgainstTheSchemaOfItsStatus($sample['status'], self::without($sample['body'], ...$path)));
    }

    #[Test]
    public function theSchemaShouldNameEveryPermissionOfTheWorkspaceAndNoOther(): void
    {
        $schema = json_decode((string) file_get_contents(self::MESSAGES.'workspace.meeting_access.schema.json'), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($schema);

        self::assertSame(
            array_map(static fn (WorkspacePermission $permission): string => $permission->value, WorkspacePermission::cases()),
            $schema['properties']['permissions']['items']['enum'] ?? null,
        );
    }

    #[Test]
    #[DataProvider('samples')]
    public function aBodyWithAFieldTheSchemaDoesNotNameShouldNotMatchIt(string $name): void
    {
        $sample = self::sample($name);

        self::assertNotSame([], self::errorsAgainstTheSchemaOfItsStatus($sample['status'], [...$sample['body'], 'grants' => ['view']]));
    }

    #[Test]
    public function limitsWithAFieldTheSchemaDoesNotNameShouldNotMatchIt(): void
    {
        $body = self::sample('workspace.meeting_access.member')['body'];
        self::assertIsArray($body['limits']);
        $body['limits'] = [...$body['limits'], 'recordings' => 1];

        self::assertNotSame([], self::errorsAgainstTheSchemaOfItsStatus(200, $body));
    }

    #[Test]
    public function aPermissionTheEndpointDoesNotSendShouldNotMatchTheSchema(): void
    {
        $body = self::sample('workspace.meeting_access.member')['body'];
        $body['permissions'] = ['view', 'record_meetings'];

        self::assertNotSame([], self::errorsAgainstTheSchemaOfItsStatus(200, $body));
    }

    #[Test]
    #[DataProvider('refusals')]
    public function anErrorWithAFieldTheSchemaDoesNotNameShouldNotMatchIt(string $name): void
    {
        $body = self::sample($name)['body'];
        self::assertIsArray($body['errors']);
        self::assertIsArray($body['errors'][0]);
        $body['errors'][0] = [...$body['errors'][0], 'source' => ['header' => 'Authorization']];

        self::assertNotSame([], self::errorsAgainstTheSchemaOfItsStatus(401, $body));
    }

    #[Test]
    public function aCodeOtherThanTheMembersTokenRefusedShouldNotMatchTheSchema(): void
    {
        $body = self::sample('workspace.meeting_access.members_token_refused')['body'];
        self::assertIsArray($body['errors']);
        self::assertIsArray($body['errors'][0]);
        $body['errors'][0]['code'] = 'token_expired';

        self::assertNotSame([], self::errorsAgainstTheSchemaOfItsStatus(401, $body));
    }
}
