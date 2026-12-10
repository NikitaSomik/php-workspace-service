<?php

declare(strict_types=1);

namespace App\Tests\Application\Messaging;

use App\Auth\Contract\Signal\LoggedOut;
use App\Shared\Contract\Signal;
use App\Shared\Messaging\EventPublisher;
use App\Tests\Support\OutboxRelay;
use App\Workspace\Contract\Signal\MemberPermissionsChanged;
use App\Workspace\Contract\Signal\MembershipEnded;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\SerializedMessageStamp;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Attribute\ResetDatabase;

/**
 * Pins what Meet and Transcript read: the type name and the JSON body of each signal, against
 * the sample they copy, and the sample against its schema (ADR 0046).
 */
#[ResetDatabase]
final class AccessSignalWireFormTest extends KernelTestCase
{
    private const string MESSAGES = __DIR__.'/../../../docs/messages/';

    /** @return iterable<string, array{string, object}> */
    public static function signals(): iterable
    {
        $workspaceId = Uuid::fromString('0193f2d4-5b7a-7c3e-9a1b-2c4d6e8f0a1b');

        yield 'membership ended' => ['workspace.membership_ended', new MembershipEnded($workspaceId, userId: 42)];
        yield 'member permissions changed' => ['workspace.member_permissions_changed', new MemberPermissionsChanged($workspaceId, userId: 42)];
        yield 'logged out' => ['auth.logged_out', new LoggedOut('8f3a6c1e9b2d4f70a5c8e1b3d6f9a2c4')];
    }

    /** @return iterable<string, array{string}> */
    public static function typeNames(): iterable
    {
        foreach (self::signals() as $case => [$typeName]) {
            yield $case => [$typeName];
        }
    }

    private static function samplePath(string $typeName): string
    {
        return self::MESSAGES.$typeName.'.sample.json';
    }

    /** @return array<string, mixed> */
    private static function sample(string $typeName): array
    {
        $sample = json_decode((string) file_get_contents(self::samplePath($typeName)), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($sample);

        return $sample;
    }

    /** @param array<string, mixed> $body */
    private static function errorsAgainstTheSchema(string $typeName, array $body): array
    {
        $validator = new Validator();
        $data = json_decode((string) json_encode($body, \JSON_THROW_ON_ERROR), flags: \JSON_THROW_ON_ERROR);
        $validator->validate($data, (object) ['$ref' => 'file://'.realpath(self::MESSAGES.$typeName.'.schema.json')]);

        return $validator->getErrors();
    }

    /** @return array{string, array<string, mixed>} the type header and the body, as the services' exchange gets them */
    private function sentOnTheExchange(object $signal): array
    {
        self::getMessengerTransport('access_signals')->send(new Envelope($signal));
        [$sent] = self::getQueuedMessages('access_signals');
        $body = $sent->last(SerializedMessageStamp::class)?->getSerializedMessage();
        self::assertIsString($body, 'The exchange must carry the message serialized, not as a PHP object.');

        /** @var SerializerInterface $serializer */
        $serializer = static::getContainer()->get('messenger.transport.interop_serializer');
        $type = $serializer->encode(new Envelope($signal))['headers']['type'] ?? null;
        self::assertIsString($type);

        $decoded = json_decode($body, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return [$type, $decoded];
    }

    #[Test]
    #[DataProvider('signals')]
    public function aSignalShouldLeaveUnderItsTypeNameWithTheBodyOfItsSample(string $typeName, object $signal): void
    {
        [$type, $body] = $this->sentOnTheExchange($signal);

        self::assertSame($typeName, $type);
        self::assertSame(self::sample($typeName), $body);
    }

    #[Test]
    #[DataProvider('signals')]
    public function aBareSignalShouldLeaveWithOnlyItsTypeAndContentType(string $typeName, object $signal): void
    {
        /** @var SerializerInterface $serializer */
        $serializer = static::getContainer()->get('messenger.transport.interop_serializer');

        $headers = $serializer->encode(new Envelope($signal))['headers'] ?? [];

        self::assertSame(['type' => $typeName, 'Content-Type' => 'application/json'], $headers);
    }

    #[Test]
    #[DataProvider('signals')]
    public function aPublishedSignalShouldLeaveWithItsIdentityHeadersAndNoPhpClass(string $typeName, object $signal): void
    {
        self::assertInstanceOf(Signal::class, $signal);
        static::getContainer()->get(EventPublisher::class)->publish($signal);
        static::getContainer()->get(OutboxRelay::class)->relayEverythingWaiting();
        [$relayed] = self::getQueuedMessages('access_signals');

        /** @var SerializerInterface $serializer */
        $serializer = static::getContainer()->get('messenger.transport.interop_serializer');
        $encoded = $serializer->encode($relayed);
        $headers = $encoded['headers'] ?? [];
        ksort($headers);

        self::assertSame(['Content-Type', 'correlation_id', 'message_id', 'type'], array_keys($headers));
        self::assertSame($typeName, $headers['type']);
        self::assertMatchesRegularExpression('/^[0-9a-f-]{32,36}$/', $headers['message_id']);
        self::assertSame(self::sample($typeName), json_decode($encoded['body'], true, flags: \JSON_THROW_ON_ERROR));
    }

    #[Test]
    #[DataProvider('signals')]
    public function aSignalReadFromTheExchangeShouldBeTheSignalSent(string $typeName, object $signal): void
    {
        /** @var SerializerInterface $serializer */
        $serializer = static::getContainer()->get('messenger.transport.interop_serializer');

        $received = $serializer->decode([
            'body' => (string) file_get_contents(self::samplePath($typeName)),
            'headers' => ['type' => $typeName, 'Content-Type' => 'application/json'],
        ]);

        self::assertEquals($signal, $received->getMessage());
    }

    #[Test]
    #[DataProvider('typeNames')]
    public function aSampleShouldMatchItsSchema(string $typeName): void
    {
        self::assertSame([], self::errorsAgainstTheSchema($typeName, self::sample($typeName)));
    }

    #[Test]
    #[DataProvider('typeNames')]
    public function aBodyMissingAFieldShouldNotMatchItsSchema(string $typeName): void
    {
        $sample = self::sample($typeName);
        array_pop($sample);

        self::assertNotSame([], self::errorsAgainstTheSchema($typeName, $sample));
    }

    #[Test]
    #[DataProvider('typeNames')]
    public function aBodyWithAFieldTheSchemaDoesNotNameShouldNotMatchIt(string $typeName): void
    {
        self::assertNotSame([], self::errorsAgainstTheSchema($typeName, [...self::sample($typeName), 'permissions' => ['view']]));
    }
}
