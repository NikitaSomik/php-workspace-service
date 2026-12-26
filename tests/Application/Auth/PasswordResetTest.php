<?php

declare(strict_types=1);

namespace App\Tests\Application\Auth;

use App\Auth\Contract\PasswordChanged;
use App\Auth\Contract\PasswordResetLinks;
use App\Auth\Entity\User;
use App\Auth\RefreshToken\RandomRefreshTokenGenerator;
use App\Auth\RefreshToken\RefreshTokenHash;
use App\Fixtures\Auth\RefreshTokenFactory;
use App\Fixtures\Auth\UserFactory;
use App\Tests\ApiTestCase;
use App\Tests\Support\FlushFailureToggle;
use App\Tests\Support\OutboxRelay;
use App\Tests\Support\PwnedPasswordsStub;
use App\Tests\Support\ReadsLogs;
use Doctrine\DBAL\Connection;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use Monolog\Level;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\Response;

final class PasswordResetTest extends ApiTestCase
{
    use ClockSensitiveTrait;
    use ReadsLogs;

    private const string NEW_PASSWORD = 'plum-anchor-violet-74';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = UserFactory::createOne(['email' => 'user@example.com']);
    }

    private function tokenOfANewLink(?\DateTimeImmutable $requestedAt = null): string
    {
        $link = static::getContainer()->get(PasswordResetLinks::class)->replaceLinkOf($this->user->id(), $requestedAt ?? new \DateTimeImmutable());
        self::assertNotNull($link);

        return $link->token;
    }

    private function setPassword(string $token, string $password = self::NEW_PASSWORD): Response
    {
        return $this->post($this->route('api_auth_password_reset_set_password'), ['token' => $token, 'password' => $password]);
    }

    private function assertSignInAnswers(int $status, string $password): void
    {
        $this->clearCookies()->post($this->route('api_auth_login'), ['email' => 'user@example.com', 'password' => $password]);
        self::assertResponseStatusCodeSame($status);
    }

    private function refreshTokenOf(User $user): string
    {
        $token = (new RandomRefreshTokenGenerator())->generate();
        RefreshTokenFactory::createOne(['token' => RefreshTokenHash::fromPlain($token), 'user' => $user]);

        return $token;
    }

    private function assertRefreshAnswers(int $status, string $refreshToken): void
    {
        $this->clearCookies()->setCookie('refresh_token', $refreshToken)->post($this->route('api_auth_refresh'));
        self::assertResponseStatusCodeSame($status);
    }

    #[Test]
    public function newPasswordShouldSignInAndTheOldOneShouldNot(): void
    {
        $response = $this->setPassword($this->tokenOfANewLink());

        self::assertResponseStatusCodeSame(204);
        self::assertSame('', $response->getContent());
        $this->assertSignInAnswers(204, self::NEW_PASSWORD);
        $this->assertSignInAnswers(401, 'password');
    }

    #[Test]
    public function everySessionOfTheUserShouldEndAndNobodyElses(): void
    {
        $laptop = $this->refreshTokenOf($this->user);
        $phone = $this->refreshTokenOf($this->user);
        $another = $this->refreshTokenOf(UserFactory::createOne());

        $this->setPassword($this->tokenOfANewLink());

        self::assertResponseStatusCodeSame(204);
        $this->assertRefreshAnswers(401, $laptop);
        $this->assertRefreshAnswers(401, $phone);
        $this->assertRefreshAnswers(204, $another);
    }

    #[Test]
    public function sessionEndedBeforeShouldKeepWhenItEnded(): void
    {
        $this->refreshTokenOf($this->user);
        $connection = static::getContainer()->get(Connection::class);
        $connection->executeStatement("UPDATE refresh_token_families SET revoked_at = '2026-01-01 10:00:00+00'");

        $this->setPassword($this->tokenOfANewLink());

        self::assertSame('2026-01-01 10:00:00', $connection->fetchOne("SELECT revoked_at AT TIME ZONE 'UTC' FROM refresh_token_families"));
    }

    #[Test]
    public function accessTokenAlreadyIssuedShouldGoOnWorking(): void
    {
        $accessToken = static::getContainer()->get(JWTTokenManagerInterface::class)->create($this->user);
        $this->setCookie('access_token', $accessToken);

        $this->setPassword($this->tokenOfANewLink());
        self::assertResponseStatusCodeSame(204);

        $this->setCookie('access_token', $accessToken)->get($this->route('api_profile_me'));
        self::assertResponseStatusCodeSame(200);
    }

    #[Test]
    public function answerShouldSignNobodyInAndClearTheCookiesAsALogoutDoes(): void
    {
        $response = $this->setPassword($this->tokenOfANewLink());

        $cookies = array_map(static fn (Cookie $cookie): array => [$cookie->getName(), $cookie->getPath(), $cookie->getValue()], $response->headers->getCookies());
        self::assertEqualsCanonicalizing([['access_token', '/', null], ['refresh_token', '/api/v1/auth', null]], $cookies);
        self::assertResponseHeaderSame('Clear-Site-Data', '"cookies"');
    }

    #[Test]
    public function linkShouldWorkOnlyOnce(): void
    {
        $token = $this->tokenOfANewLink();
        $this->setPassword($token);

        $response = $this->setPassword($token, 'another-anchor-violet-75');

        self::assertResponseStatusCodeSame(404);
        self::assertSame('The link has expired, was used or was replaced by a newer one.', $this->json($response)['errors'][0]['detail']);
        $this->assertSignInAnswers(204, self::NEW_PASSWORD);
    }

    #[Test]
    public function newLinkMayBeAskedForAtOnceAfterThePasswordIsSet(): void
    {
        for ($i = 1; $i <= 3; ++$i) {
            $this->post($this->route('api_auth_password_reset_request_link'), ['email' => 'user@example.com']);
        }
        $this->setPassword($this->tokenOfANewLink());
        $before = static::getContainer()->get(OutboxRelay::class)->countWaiting();

        $this->post($this->route('api_auth_password_reset_request_link'), ['email' => 'user@example.com']);

        self::assertSame($before + 1, static::getContainer()->get(OutboxRelay::class)->countWaiting());
    }

    #[Test]
    public function linkReplacedByANewerOneShouldReturn404(): void
    {
        $replaced = $this->tokenOfANewLink();
        $newest = $this->tokenOfANewLink();

        $this->setPassword($replaced);
        self::assertResponseStatusCodeSame(404);

        $this->setPassword($newest);
        self::assertResponseStatusCodeSame(204);
    }

    #[Test]
    public function linkShouldWorkUntilTheLastSecondOfItsHour(): void
    {
        $now = new \DateTimeImmutable('2026-12-26 10:00:00+00:00');
        static::mockTime($now);
        $token = $this->tokenOfANewLink($now);
        static::mockTime($now->modify('+59 minutes 59 seconds'));

        $this->setPassword($token);

        self::assertResponseStatusCodeSame(204);
    }

    #[Test]
    public function linkShouldReturn404OnceItsHourIsOver(): void
    {
        $now = new \DateTimeImmutable('2026-12-26 10:00:00+00:00');
        static::mockTime($now);
        $token = $this->tokenOfANewLink($now);
        static::mockTime($now->modify('+1 hour'));

        $this->setPassword($token);

        self::assertResponseStatusCodeSame(404);
        $this->assertSignInAnswers(204, 'password');
    }

    #[Test]
    public function inventedLinkShouldReturn404(): void
    {
        $this->tokenOfANewLink();

        $this->setPassword(str_repeat('0', 64));

        self::assertResponseStatusCodeSame(404);
    }

    /** @return iterable<string, array{string}> */
    public static function refusedPasswords(): iterable
    {
        yield 'blank' => [''];
        yield 'too short' => ['1234567'];
        yield 'too long' => [str_repeat('a', 101)];
        yield 'leaked' => [PwnedPasswordsStub::LEAKED_PASSWORD];
    }

    #[Test]
    #[DataProvider('refusedPasswords')]
    public function refusedPasswordShouldReturn422AndLeaveTheLinkWorking(string $password): void
    {
        $token = $this->tokenOfANewLink();

        $response = $this->setPassword($token, $password);

        self::assertResponseStatusCodeSame(422);
        self::assertContains('/password', $this->errorPointers($response));
        $this->setPassword($token);
        self::assertResponseStatusCodeSame(204);
    }

    #[Test]
    public function refusedPasswordWithADeadLinkShouldReturn422(): void
    {
        $this->setPassword(str_repeat('0', 64), '1234567');

        self::assertResponseStatusCodeSame(422);
    }

    #[Test]
    public function passwordShouldBeAcceptedWhenTheBreachLookupIsUnreachable(): void
    {
        $token = $this->tokenOfANewLink();
        static::getContainer()->get(PwnedPasswordsStub::class)->makeUnreachable();

        $this->setPassword($token, PwnedPasswordsStub::LEAKED_PASSWORD);

        self::assertResponseStatusCodeSame(204);
    }

    /** @return iterable<string, array{array<string, string>, string}> */
    public static function incompleteBodies(): iterable
    {
        yield 'empty token' => [['token' => '', 'password' => self::NEW_PASSWORD], '/token'];
        yield 'no token' => [['password' => self::NEW_PASSWORD], '/token'];
        yield 'no password' => [['token' => 'a-token'], '/password'];
    }

    /** @param array<string, string> $body */
    #[Test]
    #[DataProvider('incompleteBodies')]
    public function incompleteBodyShouldReturn422(array $body, string $pointer): void
    {
        $response = $this->post($this->route('api_auth_password_reset_set_password'), $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame([$pointer], $this->errorPointers($response));
    }

    #[Test]
    public function bodyThatIsNotJsonShouldReturn415(): void
    {
        $this->sendRaw('POST', $this->route('api_auth_password_reset_set_password'), 'application/x-www-form-urlencoded', 'token=a&password=b');

        self::assertResponseStatusCodeSame(415);
    }

    #[Test]
    public function thirtyFirstRequestFromOneIpShouldReturn429(): void
    {
        for ($i = 1; $i <= 30; ++$i) {
            $this->setPassword('invented');
            self::assertResponseStatusCodeSame(404);
        }

        $response = $this->setPassword('invented');

        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThan(0, (int) $response->headers->get('Retry-After'));
    }

    #[Test]
    public function failureAfterThePasswordIsSetShouldChangeNothing(): void
    {
        $refreshToken = $this->refreshTokenOf($this->user);
        $token = $this->tokenOfANewLink();
        $failure = static::getContainer()->get(FlushFailureToggle::class);
        $failure->enable();

        $this->setPassword($token);

        self::assertResponseStatusCodeSame(500);
        self::assertSame(1, $failure->outboxRowsAtFailure());
        self::assertSame([], $this->replacedPasswords());
        self::assertSame(0, static::getContainer()->get(OutboxRelay::class)->countWaiting());
        $this->assertRefreshAnswers(204, $refreshToken);
        $this->assertSignInAnswers(204, 'password');
        $this->setPassword($token);
        self::assertResponseStatusCodeSame(204);
    }

    /** @return list<array{Level, string, array<string, mixed>}> */
    private function replacedPasswords(): array
    {
        return array_values(array_filter($this->logRecordsOf('security'), static fn (array $record): bool => 'Password replaced by a reset link.' === $record[1]));
    }

    #[Test]
    public function changeShouldBePublishedAndLoggedWithTheUserOnly(): void
    {
        $token = $this->tokenOfANewLink();

        $this->setPassword($token);

        self::assertSame([[Level::Warning, 'Password replaced by a reset link.', ['user_id' => $this->user->id()]]], $this->replacedPasswords());
        $this->assertNotLogged($token);
        $this->assertNotLogged(self::NEW_PASSWORD);
        $this->assertNotLogged('user@example.com');
        static::getContainer()->get(OutboxRelay::class)->relayEverythingWaiting();
        $facts = self::getQueuedMessages('async');
        self::assertCount(1, $facts);
        self::assertEquals(new PasswordChanged($this->user->id()), $facts[0]->getMessage());
    }

    #[Test]
    public function refusedPasswordAndItsLinkShouldNotBeLogged(): void
    {
        $token = $this->tokenOfANewLink();

        $this->setPassword($token, PwnedPasswordsStub::LEAKED_PASSWORD);

        self::assertResponseStatusCodeSame(422);
        $this->assertNotLogged($token);
        $this->assertNotLogged(PwnedPasswordsStub::LEAKED_PASSWORD);
    }

    #[Test]
    public function deadLinkAndItsPasswordShouldNotBeLogged(): void
    {
        $this->setPassword(str_repeat('0', 64));

        self::assertResponseStatusCodeSame(404);
        $this->assertNotLogged(str_repeat('0', 64));
        $this->assertNotLogged(self::NEW_PASSWORD);
    }
}
