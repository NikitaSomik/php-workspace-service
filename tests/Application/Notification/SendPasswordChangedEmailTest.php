<?php

declare(strict_types=1);

namespace App\Tests\Application\Notification;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Tests\ApiTestCase;
use App\Tests\Support\OutboxRelay;
use App\Tests\Support\ReadsLogs;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Monolog\Level;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Mime\Email;

/** From the request for a link, whose letter is the first email, to the letter that says the password was changed. */
final class SendPasswordChangedEmailTest extends ApiTestCase
{
    use ReadsLogs;

    private const string NEW_PASSWORD = 'plum-anchor-violet-74';

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = UserFactory::createOne(['email' => 'user@example.com']);
    }

    private function handleAsTheWorker(): void
    {
        // The worker is another process: it has loaded nothing yet.
        static::getContainer()->get(EntityManagerInterface::class)->clear();
        self::consumeQueuedMessages('async');
    }

    private function lastEmail(): Email
    {
        $email = array_last(self::getMailerMessages());
        self::assertInstanceOf(Email::class, $email);

        return $email;
    }

    /** @return string the token of the link that set it */
    private function changeThePasswordThroughTheLetter(): string
    {
        $this->post($this->route('api_auth_password_reset_request_link'), ['email' => 'user@example.com']);
        static::getContainer()->get(OutboxRelay::class)->relayEverythingWaiting();
        $this->handleAsTheWorker();
        self::assertSame(1, preg_match('~/reset-password#([0-9a-f]{64})$~m', (string) $this->lastEmail()->getTextBody(), $link));

        $this->post($this->route('api_auth_password_reset_set_password'), ['token' => $link[1], 'password' => self::NEW_PASSWORD]);
        self::assertResponseStatusCodeSame(204);
        static::getContainer()->get(OutboxRelay::class)->relayEverythingWaiting();

        return $link[1];
    }

    #[Test]
    public function userShouldBeToldThatTheirPasswordWasChanged(): void
    {
        $token = $this->changeThePasswordThroughTheLetter();
        $this->handleAsTheWorker();

        self::assertEmailCount(2);
        $email = $this->lastEmail();
        self::assertEmailAddressContains($email, 'To', 'user@example.com');
        self::assertEmailHeaderSame($email, 'Subject', 'Your password was changed');
        self::assertMatchesRegularExpression('~^http://localhost/forgot-password$~m', (string) $email->getTextBody());
        self::assertNull($email->getHtmlBody());
        self::assertStringNotContainsString($token, $email->toString());
        self::assertStringNotContainsString(self::NEW_PASSWORD, $email->toString());
        self::assertEquals([Level::Info, 'Password changed email sent', ['user_id' => $this->user->id()]], array_last($this->logRecordsOf('notification')));
        $this->assertNotLogged('user@example.com');

        $this->post($this->route('api_auth_login'), ['email' => 'user@example.com', 'password' => self::NEW_PASSWORD]);
        self::assertResponseStatusCodeSame(204);
    }

    #[Test]
    public function aFactDeliveredTwiceShouldSendOneEmail(): void
    {
        $this->changeThePasswordThroughTheLetter();
        $fact = self::getQueuedMessages('async')[0];
        $this->handleAsTheWorker();

        self::getMessengerTransport('async')->send($fact);
        $this->handleAsTheWorker();

        self::assertEmailCount(2);
    }

    #[Test]
    public function userGoneBeforeDeliveryShouldBeSentNothing(): void
    {
        $userId = $this->user->id();
        $this->changeThePasswordThroughTheLetter();
        static::getContainer()->get(Connection::class)->delete('users', ['id' => $userId]);

        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        self::assertEquals([Level::Info, 'Password changed email not sent', ['user_id' => $userId, 'reason' => 'user_gone']], array_last($this->logRecordsOf('notification')));
    }

    #[Test]
    public function addressTheMailLibraryRefusesShouldBeSentNothing(): void
    {
        $this->changeThePasswordThroughTheLetter();
        static::getContainer()->get(Connection::class)->update('users', ['email' => 'a..b@example.com'], ['id' => $this->user->id()]);

        $this->handleAsTheWorker();

        self::assertEmailCount(1);
        self::assertSame([], self::getQueuedMessages('async'));
        self::assertEquals([Level::Warning, 'Password changed email not sent', ['user_id' => $this->user->id(), 'reason' => 'unusable_address']], array_last($this->logRecordsOf('notification')));
        $this->assertNotLogged('a..b@example.com');
    }
}
