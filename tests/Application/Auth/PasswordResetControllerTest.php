<?php

declare(strict_types=1);

namespace App\Tests\Application\Auth;

use App\Auth\Contract\PasswordResetRequested;
use App\Fixtures\Auth\UserFactory;
use App\Tests\ApiTestCase;
use App\Tests\Support\OutboxRelay;
use App\Tests\Support\ReadsLogs;
use Monolog\Level;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\HttpFoundation\Response;

final class PasswordResetControllerTest extends ApiTestCase
{
    use ClockSensitiveTrait;
    use ReadsLogs;

    private function askForALink(string $email): Response
    {
        return $this->post($this->route('api_auth_password_reset_request_link'), ['email' => $email]);
    }

    private function countWaitingFacts(): int
    {
        return static::getContainer()->get(OutboxRelay::class)->countWaiting();
    }

    #[Test]
    public function requestForAnAccountInAnyCaseShouldPublishAFactWithTheUserAndTheTimeOnly(): void
    {
        $now = new \DateTimeImmutable('2026-12-26 10:00:00+00:00');
        static::mockTime($now);
        $user = UserFactory::createOne(['email' => 'user@example.com']);

        $response = $this->askForALink('User@Example.COM');

        self::assertResponseStatusCodeSame(202);
        self::assertSame('', $response->getContent());
        static::getContainer()->get(OutboxRelay::class)->relayEverythingWaiting();
        $facts = self::getQueuedMessages('async');
        self::assertCount(1, $facts);
        self::assertEquals(new PasswordResetRequested(userId: $user->id(), requestedAt: $now), $facts[0]->getMessage());
    }

    #[Test]
    public function requestForAnUnknownEmailShouldAnswerTheSameAndPublishNothing(): void
    {
        UserFactory::createOne(['email' => 'user@example.com']);
        $known = $this->askForALink('user@example.com');
        self::assertSame(1, $this->countWaitingFacts());

        $unknown = $this->askForALink('nobody@example.com');

        self::assertResponseStatusCodeSame(202);
        self::assertSame([], array_filter($this->logRecordsOf('security'), static fn (array $record): bool => Level::Debug !== $record[0]));
        $this->assertNotLogged('nobody@example.com');
        self::assertSame(1, $this->countWaitingFacts());
        self::assertSame($known->getContent(), $unknown->getContent());
        $known->headers->remove('Date');
        $unknown->headers->remove('Date');
        $known->headers->remove('X-Request-Id');
        $unknown->headers->remove('X-Request-Id');
        self::assertSame($known->headers->all(), $unknown->headers->all());
    }

    #[Test]
    public function fourthRequestForAUserWithinAnHourShouldAnswer202AndPublishNothing(): void
    {
        $user = UserFactory::createOne(['email' => 'user@example.com']);
        $withheld = [Level::Warning, 'Password reset email withheld.', ['user_id' => $user->id()]];
        for ($i = 1; $i <= 3; ++$i) {
            $this->askForALink('user@example.com');
        }
        self::assertSame(3, $this->countWaitingFacts());
        self::assertNotContains($withheld, $this->logRecordsOf('security'));

        $this->askForALink('USER@example.com');

        self::assertResponseStatusCodeSame(202);
        self::assertSame(3, $this->countWaitingFacts());
        self::assertContains($withheld, $this->logRecordsOf('security'));
    }

    #[Test]
    public function requestsForAUserShouldNotCountForAnother(): void
    {
        UserFactory::createOne(['email' => 'user@example.com']);
        UserFactory::createOne(['email' => 'other@example.com']);
        for ($i = 1; $i <= 3; ++$i) {
            $this->askForALink('user@example.com');
        }

        $this->askForALink('other@example.com');

        self::assertSame(4, $this->countWaitingFacts());
    }

    #[Test]
    public function eleventhRequestFromOneIpShouldReturn429(): void
    {
        $this->fromIp('203.0.113.10');
        for ($i = 1; $i <= 10; ++$i) {
            $this->askForALink(sprintf('nobody%d@example.com', $i));
            self::assertResponseStatusCodeSame(202);
        }

        $response = $this->askForALink('one-too-many@example.com');

        self::assertResponseStatusCodeSame(429);
        self::assertGreaterThan(0, (int) $response->headers->get('Retry-After'));

        $this->fromIp('203.0.113.20')->askForALink('one-too-many@example.com');
        self::assertResponseStatusCodeSame(202);
    }

    #[Test]
    #[TestWith([['email' => '']])]
    #[TestWith([['email' => 'not-an-email']])]
    #[TestWith([['name' => 'Anna Müller']])]
    public function requestWithoutAValidEmailShouldReturn422(array $body): void
    {
        $response = $this->post($this->route('api_auth_password_reset_request_link'), $body);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['/email'], $this->errorPointers($response));
    }

    #[Test]
    public function emailLongerThanAnAccountCanHaveShouldReturn422(): void
    {
        $response = $this->askForALink(str_repeat('a', 169).'@example.com');

        self::assertResponseStatusCodeSame(422);
        self::assertSame(['/email'], $this->errorPointers($response));
    }

    #[Test]
    public function emailThatRegistrationAcceptsShouldBeAccepted(): void
    {
        UserFactory::createOne(['email' => 'a..b@example.com']);

        $this->askForALink('a..b@example.com');

        self::assertResponseStatusCodeSame(202);
        self::assertSame(1, $this->countWaitingFacts());
    }

    #[Test]
    public function bodyThatIsNotJsonShouldReturn415(): void
    {
        $this->sendRaw('POST', $this->route('api_auth_password_reset_request_link'), 'application/x-www-form-urlencoded', 'email=user@example.com');

        self::assertResponseStatusCodeSame(415);
    }

    #[Test]
    public function staleAccessTokenShouldNotKeepAUserFromAsking(): void
    {
        $this->setCookie('access_token', 'stale');

        $this->askForALink('user@example.com');

        self::assertResponseStatusCodeSame(202);
    }

    #[Test]
    public function emailShouldNotBeLogged(): void
    {
        UserFactory::createOne(['email' => 'user@example.com']);
        for ($i = 1; $i <= 4; ++$i) {
            $this->askForALink('user@example.com');
            $this->assertNotLogged('user@example.com');
        }
    }
}
