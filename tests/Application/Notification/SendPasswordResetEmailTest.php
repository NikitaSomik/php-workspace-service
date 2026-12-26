<?php

declare(strict_types=1);

namespace App\Tests\Application\Notification;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Tests\ApiTestCase;
use App\Tests\Support\MailFailureToggle;
use App\Tests\Support\OutboxRelay;
use App\Tests\Support\ReadsLogs;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Level;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Mime\Email;

final class SendPasswordResetEmailTest extends ApiTestCase
{
    use ClockSensitiveTrait;
    use ReadsLogs;

    private MockClock $clock;
    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $clock = static::mockTime(new \DateTimeImmutable('2026-12-26 10:00:00+00:00'));
        self::assertInstanceOf(MockClock::class, $clock);
        $this->clock = $clock;
        $this->user = UserFactory::createOne(['email' => 'user@example.com']);
    }

    private function askForALink(): void
    {
        $this->post($this->route('api_auth_password_reset_request_link'), ['email' => 'user@example.com']);
        self::assertResponseStatusCodeSame(202);
        static::getContainer()->get(OutboxRelay::class)->relayEverythingWaiting();
    }

    private function handleAsTheWorker(): void
    {
        // The worker is another process: it has loaded nothing yet.
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        self::consumeQueuedMessages('async');
    }

    /** What a failed send handed to Mailer is among its messages too. */
    private function lastEmail(): Email
    {
        $email = array_last(self::getMailerMessages());
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    private function tokenIn(Email $email): string
    {
        self::assertSame(1, preg_match('~^http://localhost/reset-password#([0-9a-f]{64})$~m', (string) $email->getTextBody(), $link));

        return $link[1];
    }

    /** @return list<array<string, mixed>> */
    private function storedLinks(): array
    {
        return static::getContainer()->get(Connection::class)->fetchAllAssociative("SELECT user_id, token_hash, expires_at AT TIME ZONE 'UTC' AS expires_at FROM password_reset_links");
    }

    /** @return array<string, mixed> */
    private function linkOf(string $token, string $expiresAt): array
    {
        return ['user_id' => $this->user->id(), 'token_hash' => hash('sha256', $token), 'expires_at' => $expiresAt];
    }

    #[Test]
    public function userShouldGetALinkThatLivesUntilAnHourAfterTheRequest(): void
    {
        $this->askForALink();
        $this->clock->modify('+20 minutes');

        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        $email = $this->lastEmail();
        self::assertEmailAddressContains($email, 'To', 'user@example.com');
        self::assertEmailHeaderSame($email, 'Subject', 'Set a new password');
        self::assertEmailTextBodyContains($email, 'works once, until 26 December 2026, 11:00 UTC');
        self::assertNull($email->getHtmlBody());
        self::assertSame([$this->linkOf($this->tokenIn($email), '2026-12-26 11:00:00')], $this->storedLinks());
    }

    #[Test]
    public function requestShouldOnlyWriteTheFact(): void
    {
        $this->askForALink();

        self::assertEmailCount(0);
        self::assertSame([], $this->storedLinks());
    }

    #[Test]
    public function linkOfASecondEmailShouldReplaceTheFirst(): void
    {
        $this->askForALink();
        $this->handleAsTheWorker();
        $first = $this->tokenIn($this->lastEmail());
        $this->clock->modify('+5 minutes');

        $this->askForALink();
        $this->handleAsTheWorker();

        $second = $this->tokenIn($this->lastEmail());
        self::assertNotSame($first, $second);
        self::assertSame([$this->linkOf($second, '2026-12-26 11:05:00')], $this->storedLinks());
    }

    #[Test]
    public function aFactDeliveredTwiceShouldSendOneEmail(): void
    {
        $this->askForALink();
        $fact = self::getQueuedMessages('async')[0];
        $this->handleAsTheWorker();

        self::getMessengerTransport('async')->send($fact);
        $this->handleAsTheWorker();

        self::assertEmailCount(1);
    }

    #[Test]
    public function aFailedSendShouldKeepTheOldLinkAndTheRetryShouldSendANewOne(): void
    {
        $this->askForALink();
        $this->handleAsTheWorker();
        $old = $this->tokenIn($this->lastEmail());
        $this->askForALink();
        static::getContainer()->get(MailFailureToggle::class)->failNextSends(1);

        self::consumeQueuedMessages('async', limit: 1);

        $unsent = $this->tokenIn($this->lastEmail());
        self::assertNotSame($old, $unsent);
        self::assertSame([$this->linkOf($old, '2026-12-26 11:00:00')], $this->storedLinks());
        $this->assertNotLogged($unsent);

        $this->handleAsTheWorker();

        self::assertSame([$this->linkOf($this->tokenIn($this->lastEmail()), '2026-12-26 11:00:00')], $this->storedLinks());
    }

    #[Test]
    public function requestOlderThanAnHourShouldSendNothingAndKeepTheLink(): void
    {
        $this->askForALink();
        $this->handleAsTheWorker();
        $links = $this->storedLinks();
        $this->askForALink();
        $this->clock->modify('+1 hour');

        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        self::assertSame($links, $this->storedLinks());
        self::assertEquals([Level::Info, 'Password reset email not sent', ['user_id' => $this->user->id(), 'reason' => 'too_late']], array_last($this->logRecordsOf('notification')));
    }

    #[Test]
    public function olderRequestDeliveredLateShouldNotReplaceTheLinkOfANewerOne(): void
    {
        $this->askForALink();
        $older = self::getQueuedMessages('async')[0];
        self::getMessengerTransport('async')->reject($older);
        $this->clock->modify('+50 minutes');
        $this->askForALink();
        $this->handleAsTheWorker();
        $links = $this->storedLinks();
        self::assertSame([$this->linkOf($this->tokenIn($this->lastEmail()), '2026-12-26 11:50:00')], $links);

        self::getMessengerTransport('async')->send($older);
        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        self::assertSame($links, $this->storedLinks());
        self::assertEquals([Level::Info, 'Password reset email not sent', ['user_id' => $this->user->id(), 'reason' => 'too_late']], array_last($this->logRecordsOf('notification')));
    }

    #[Test]
    public function olderRequestDeliveredAfterTheNewerLinkWasUsedShouldSendNothing(): void
    {
        $this->askForALink();
        $older = self::getQueuedMessages('async')[0];
        self::getMessengerTransport('async')->reject($older);
        $this->clock->modify('+5 minutes');
        $this->askForALink();
        $this->handleAsTheWorker();
        $token = $this->tokenIn($this->lastEmail());
        $this->post($this->route('api_auth_password_reset_set_password'), ['token' => $token, 'password' => 'plum-anchor-violet-74']);
        self::assertResponseStatusCodeSame(204);

        self::getMessengerTransport('async')->send($older);
        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        self::assertEquals([Level::Info, 'Password reset email not sent', ['user_id' => $this->user->id(), 'reason' => 'too_late']], array_last($this->logRecordsOf('notification')));
    }

    #[Test]
    public function linkAskedForAfterOneWasUsedShouldWork(): void
    {
        $this->askForALink();
        $this->handleAsTheWorker();
        $this->post($this->route('api_auth_password_reset_set_password'), ['token' => $this->tokenIn($this->lastEmail()), 'password' => 'plum-anchor-violet-74']);
        self::assertResponseStatusCodeSame(204);
        $this->clock->modify('+5 minutes');

        $this->askForALink();
        $this->handleAsTheWorker();
        $this->post($this->route('api_auth_password_reset_set_password'), ['token' => $this->tokenIn($this->lastEmail()), 'password' => 'amber-kettle-north-58']);

        self::assertResponseStatusCodeSame(204);
    }

    #[Test]
    public function requestShouldBeAnsweredUntilTheLastSecondOfItsHour(): void
    {
        $this->askForALink();
        $this->clock->modify('+59 minutes 59 seconds');

        $this->handleAsTheWorker();

        self::assertEmailCount(1);
    }

    #[Test]
    public function userGoneBeforeDeliveryShouldBeSentNothing(): void
    {
        $userId = $this->user->id();
        $this->askForALink();
        static::getContainer()->get(Connection::class)->delete('users', ['id' => $userId]);

        $this->handleAsTheWorker();

        self::assertEmailCount(0);
        self::assertSame([], $this->storedLinks());
        self::assertEquals([[Level::Info, 'Password reset email not sent', ['user_id' => $userId, 'reason' => 'user_gone']]], $this->logRecordsOf('notification'));
    }

    #[Test]
    public function linkShouldGoWithItsUser(): void
    {
        $this->askForALink();
        $this->handleAsTheWorker();

        static::getContainer()->get(Connection::class)->delete('users', ['id' => $this->user->id()]);

        self::assertSame([], $this->storedLinks());
    }

    #[Test]
    public function addressTheMailLibraryRefusesShouldBeSentNothing(): void
    {
        $address = 'a..b@example.com';
        $this->askForALink();
        static::getContainer()->get(Connection::class)->update('users', ['email' => $address], ['id' => $this->user->id()]);

        $this->handleAsTheWorker();

        self::assertEmailCount(0);
        self::assertSame([], self::getQueuedMessages('async'));
        self::assertSame([], $this->storedLinks());
        self::assertEquals([[Level::Warning, 'Password reset email not sent', ['user_id' => $this->user->id(), 'reason' => 'unusable_address']]], $this->logRecordsOf('notification'));
        $this->assertNotLogged($address);
    }

    #[Test]
    public function anEmailSentShouldBeLoggedWithTheUserOnly(): void
    {
        $this->askForALink();
        $this->handleAsTheWorker();

        self::assertEquals([[Level::Info, 'Password reset email sent', ['user_id' => $this->user->id()]]], $this->logRecordsOf('notification'));
        $this->assertNotLogged($this->tokenIn($this->lastEmail()));
        $this->assertNotLogged('user@example.com');
    }
}
