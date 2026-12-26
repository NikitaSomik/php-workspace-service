<?php

declare(strict_types=1);

namespace App\Tests\Application\Auth;

use App\Auth\Entity\PasswordResetLink;
use App\Auth\Entity\User;
use App\Auth\RefreshToken\RandomRefreshTokenGenerator;
use App\Auth\RefreshToken\RefreshTokenHash;
use App\Tests\ApiTestCase;
use App\Tests\Support\ReadsLogs;
use App\Tests\Support\RivalRequest;
use DAMA\DoctrineTestBundle\Doctrine\DBAL\StaticDriver;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Monolog\Level;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Uid\Uuid;

/**
 * The rival runs on a connection of its own and sees only committed rows,
 * so the user and what they have are committed beside the test's transaction and removed after each test.
 */
final class ConcurrentPasswordResetTest extends ApiTestCase
{
    use ReadsLogs;

    private const string TOKEN = 'the-token-of-the-link';
    private const string NEW_PASSWORD = 'plum-anchor-violet-74';

    private static ?Connection $committed = null;
    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();
        $now = (new \DateTimeImmutable())->format(\DATE_ATOM);
        $this->committed()->insert('users', [
            'name' => 'Anna Müller',
            'email' => 'concurrent-reset@example.com',
            // An outdated cost: a sign-in renews this hash.
            'password' => password_hash('password', \PASSWORD_BCRYPT, ['cost' => 5]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->userId = (int) $this->committed()->lastInsertId();
        $this->committed()->insert('password_reset_links', [
            'user_id' => $this->userId,
            'token_hash' => hash('sha256', self::TOKEN),
            'expires_at' => (new \DateTimeImmutable('+1 hour'))->format(\DATE_ATOM),
        ]);
    }

    protected function tearDown(): void
    {
        // The request's transaction keeps the rows it touched locked until it is rolled back,
        // which the bundle would only do when the next test starts.
        StaticDriver::rollBack();
        $this->committed()->delete('users', ['id' => $this->userId]);
        StaticDriver::beginTransaction();

        parent::tearDown();
    }

    public static function tearDownAfterClass(): void
    {
        self::$committed?->close();
        self::$committed = null;

        parent::tearDownAfterClass();
    }

    #[Test]
    public function linkUsedByAnotherRequestMeanwhileShouldReturn404(): void
    {
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(PasswordResetLink::class, function (Connection $rival): void {
            $rival->update('users', ['password' => 'the-hash-of-the-rival'], ['id' => $this->userId]);
            $rival->update('password_reset_links', ['used_at' => (new \DateTimeImmutable())->format(\DATE_ATOM)], ['user_id' => $this->userId]);
        });

        $this->setPassword();

        self::assertTrue($rival->succeeded());
        self::assertResponseStatusCodeSame(404);
        self::assertSame('the-hash-of-the-rival', $this->storedHash());
    }

    #[Test]
    public function anotherRequestShouldWaitForTheLinkBeingUsed(): void
    {
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runBeforeUpdating(PasswordResetLink::class, fn (Connection $rival) => $rival->update('password_reset_links', ['used_at' => (new \DateTimeImmutable())->format(\DATE_ATOM)], ['user_id' => $this->userId]));

        $this->setPassword();

        self::assertFalse($rival->succeeded());
        self::assertResponseStatusCodeSame(204);
    }

    #[Test]
    public function sessionRefreshedMeanwhileShouldEndToo(): void
    {
        $familyId = Uuid::v7()->toRfc4122();
        $now = (new \DateTimeImmutable())->format(\DATE_ATOM);
        $this->committed()->insert('refresh_token_families', [
            'id' => $familyId,
            'user_id' => $this->userId,
            'created_at' => $now,
            'expires_at' => (new \DateTimeImmutable('+90 days'))->format(\DATE_ATOM),
        ]);
        $refreshed = (new RandomRefreshTokenGenerator())->generate();
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(PasswordResetLink::class, static fn (Connection $rival) => $rival->insert('refresh_tokens', [
            'token' => RefreshTokenHash::fromPlain($refreshed)->value,
            'family_id' => $familyId,
            'expires_at' => (new \DateTimeImmutable('+1 day'))->format(\DATE_ATOM),
            'created_at' => $now,
        ]));

        $this->setPassword();

        self::assertTrue($rival->succeeded());
        self::assertResponseStatusCodeSame(204);
        $this->clearCookies()->setCookie('refresh_token', $refreshed)->post($this->route('api_auth_refresh'));
        self::assertResponseStatusCodeSame(401);
    }

    #[Test]
    public function signInThatRenewsItsHashShouldNotBringTheOldPasswordBack(): void
    {
        $rival = static::getContainer()->get(RivalRequest::class);
        $rival->runAfterLoading(User::class, fn (Connection $rival) => $rival->update('users', ['password' => 'the-new-hash'], ['id' => $this->userId]));

        $this->post($this->route('api_auth_login'), ['email' => 'concurrent-reset@example.com', 'password' => 'password']);

        self::assertTrue($rival->succeeded());
        self::assertSame('the-new-hash', $this->storedHash());
        self::assertContainsEquals([Level::Info, 'Password hash not renewed: the password was replaced meanwhile.', ['user_id' => $this->userId]], $this->logRecordsOf('security'));
    }

    private function setPassword(): void
    {
        $this->post($this->route('api_auth_password_reset_set_password'), ['token' => self::TOKEN, 'password' => self::NEW_PASSWORD]);
    }

    private function storedHash(): string
    {
        return (string) static::getContainer()->get(Connection::class)->fetchOne('SELECT password FROM users WHERE id = ?', [$this->userId]);
    }

    private function committed(): Connection
    {
        return self::$committed ??= DriverManager::getConnection(static::getContainer()->get(Connection::class)->getParams());
    }
}
