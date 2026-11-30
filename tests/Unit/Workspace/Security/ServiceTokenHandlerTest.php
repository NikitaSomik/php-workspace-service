<?php

declare(strict_types=1);

namespace App\Tests\Unit\Workspace\Security;

use App\Workspace\Security\ServiceTokenHandler;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

final class ServiceTokenHandlerTest extends TestCase
{
    private const string MEET_TOKEN = 'the-meet-token';
    private const string TRANSCRIPT_TOKEN = 'the-transcript-token';

    #[Test]
    #[TestWith([self::MEET_TOKEN, 'meet'])]
    #[TestWith([self::TRANSCRIPT_TOKEN, 'transcript'])]
    public function eachServiceTokenShouldNameItsService(string $presented, string $service): void
    {
        $handler = new ServiceTokenHandler(meetServiceToken: self::MEET_TOKEN, transcriptServiceToken: self::TRANSCRIPT_TOKEN);

        self::assertSame($service, $handler->getUserBadgeFrom($presented)->getUserIdentifier());
    }

    #[Test]
    public function meetsTokenShouldWorkWhileTranscriptsIsNotSet(): void
    {
        $handler = new ServiceTokenHandler(meetServiceToken: self::MEET_TOKEN, transcriptServiceToken: '');

        self::assertSame('meet', $handler->getUserBadgeFrom(self::MEET_TOKEN)->getUserIdentifier());
    }

    #[Test]
    public function transcriptsTokenShouldWorkWhileMeetsIsNotSet(): void
    {
        $handler = new ServiceTokenHandler(meetServiceToken: '', transcriptServiceToken: self::TRANSCRIPT_TOKEN);

        self::assertSame('transcript', $handler->getUserBadgeFrom(self::TRANSCRIPT_TOKEN)->getUserIdentifier());
    }

    #[Test]
    #[TestWith([self::MEET_TOKEN, self::TRANSCRIPT_TOKEN, 'another-token'])]
    #[TestWith([self::MEET_TOKEN, self::TRANSCRIPT_TOKEN, ''])]
    #[TestWith([self::MEET_TOKEN, self::TRANSCRIPT_TOKEN, 'the-meet-tokeN'])]
    #[TestWith([self::MEET_TOKEN, self::TRANSCRIPT_TOKEN, 'the-transcript-tokeN'])]
    #[TestWith([self::MEET_TOKEN, '', ''])]
    #[TestWith(['', self::TRANSCRIPT_TOKEN, ''])]
    #[TestWith(['', '', ''])]
    #[TestWith(['', '', 'anything'])]
    public function anythingElseShouldBeRefusedAndAnUnsetTokenShouldOpenNothing(string $meetServiceToken, string $transcriptServiceToken, string $presented): void
    {
        $this->expectException(BadCredentialsException::class);

        (new ServiceTokenHandler(meetServiceToken: $meetServiceToken, transcriptServiceToken: $transcriptServiceToken))->getUserBadgeFrom($presented);
    }
}
