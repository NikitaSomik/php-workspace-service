<?php

declare(strict_types=1);

namespace App\Tests\Application\Auth;

use App\Auth\Contract\Signal\LoggedOut;
use App\Auth\Entity\User;
use App\Auth\RefreshToken\RandomRefreshTokenGenerator;
use App\Auth\RefreshToken\RefreshTokenHash;
use App\Fixtures\Auth\RefreshTokenFactory;
use App\Fixtures\Auth\UserFactory;
use App\Tests\ApiTestCase;
use App\Tests\Support\FlushFailureToggle;
use App\Tests\Support\OutboxRelay;
use Lexik\Bundle\JWTAuthenticationBundle\Encoder\JWTEncoderInterface;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

final class LoggedOutSignalTest extends ApiTestCase
{
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = UserFactory::createOne();
    }

    private function accessToken(): string
    {
        return static::getContainer()->get(JWTTokenManagerInterface::class)->create($this->user);
    }

    private function refreshToken(): string
    {
        $plainToken = (new RandomRefreshTokenGenerator())->generate();
        RefreshTokenFactory::createOne(['token' => RefreshTokenHash::fromPlain($plainToken), 'user' => $this->user]);

        return $plainToken;
    }

    private function jtiOf(string $accessToken): string
    {
        $jti = static::getContainer()->get(JWTEncoderInterface::class)->decode($accessToken)['jti'] ?? null;
        self::assertIsString($jti);

        return $jti;
    }

    private function logOutWith(string $accessToken): void
    {
        $this->setCookie('access_token', $accessToken);
        $this->post($this->route('api_auth_logout'));
    }

    private function outbox(): OutboxRelay
    {
        return static::getContainer()->get(OutboxRelay::class);
    }

    /**
     * What reaches the services' exchange once worker-outbox has relayed what the request wrote.
     *
     * @return list<object>
     */
    private function signalled(): array
    {
        $this->outbox()->relayEverythingWaiting();

        /** @var InMemoryTransport $exchange */
        $exchange = static::getContainer()->get('messenger.transport.access_signals');

        return array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), $exchange->getSent());
    }

    #[Test]
    public function loggingOutWithALiveAccessTokenShouldSignalItsId(): void
    {
        $accessToken = $this->accessToken();

        $this->logOutWith($accessToken);
        self::assertResponseStatusCodeSame(204);

        self::assertEquals([new LoggedOut($this->jtiOf($accessToken))], $this->signalled());
    }

    #[Test]
    public function loggingOutWithALiveAccessTokenAndARefreshTokenShouldSignalOnce(): void
    {
        $accessToken = $this->accessToken();
        $this->setCookieWithPath('refresh_token', $this->refreshToken(), '/api/v1/auth');

        $this->logOutWith($accessToken);
        self::assertResponseStatusCodeSame(204);

        self::assertEquals([new LoggedOut($this->jtiOf($accessToken))], $this->signalled());
    }

    #[Test]
    public function loggingOutWithoutAnAccessTokenShouldSignalNothing(): void
    {
        $this->setCookieWithPath('refresh_token', $this->refreshToken(), '/api/v1/auth');

        $this->post($this->route('api_auth_logout'));
        self::assertResponseStatusCodeSame(204);

        self::assertSame([], $this->signalled());
    }

    #[Test]
    public function loggingOutWithAnExpiredAccessTokenShouldSignalNothing(): void
    {
        $expired = static::getContainer()->get(JWTEncoderInterface::class)->encode([
            'sub' => (string) $this->user->id(),
            'jti' => 'expired-token',
            'iat' => time() - 120,
            'exp' => time() - 60,
        ]);

        $this->logOutWith($expired);
        self::assertResponseStatusCodeSame(204);

        self::assertSame([], $this->signalled());
    }

    #[Test]
    public function loggingOutWithABadlySignedAccessTokenShouldSignalNothing(): void
    {
        [$header, $payload] = explode('.', $this->accessToken());
        [, , $signatureOfAnotherToken] = explode('.', static::getContainer()->get(JWTTokenManagerInterface::class)->create(UserFactory::createOne()));

        $this->logOutWith(implode('.', [$header, $payload, $signatureOfAnotherToken]));
        self::assertResponseStatusCodeSame(204);

        self::assertSame([], $this->signalled());
    }

    #[Test]
    public function loggingOutAgainWithTheSameAccessTokenShouldSignalNothingMore(): void
    {
        $accessToken = $this->accessToken();
        $this->logOutWith($accessToken);
        self::assertResponseStatusCodeSame(204);
        $this->clearCookies();

        $this->logOutWith($accessToken);
        self::assertResponseStatusCodeSame(204);

        self::assertEquals([new LoggedOut($this->jtiOf($accessToken))], $this->signalled());
    }

    #[Test]
    public function aLogoutThatFailsAfterItsSignalIsWrittenShouldSignalNothing(): void
    {
        $failure = static::getContainer()->get(FlushFailureToggle::class);
        $failure->enable();

        $this->logOutWith($this->accessToken());
        self::assertResponseStatusCodeSame(500);

        self::assertSame(1, $failure->outboxRowsAtFailure());
        self::assertSame(0, $this->outbox()->countWaiting());
        self::assertSame([], $this->signalled());
    }
}
