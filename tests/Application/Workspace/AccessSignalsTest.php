<?php

declare(strict_types=1);

namespace App\Tests\Application\Workspace;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Fixtures\Workspace\WorkspaceFactory;
use App\Tests\ApiTestCase;
use App\Tests\Support\FlushFailureToggle;
use App\Tests\Support\OutboxRelay;
use App\Workspace\Contract\Signal\MemberPermissionsChanged;
use App\Workspace\Contract\Signal\MembershipEnded;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\WorkspaceRole;
use PHPUnit\Framework\Attributes\Test;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

final class AccessSignalsTest extends ApiTestCase
{
    private User $owner;
    private User $colleague;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->owner = UserFactory::createOne();
        $this->colleague = UserFactory::createOne();
        $this->actingAs($this->owner);
        $this->workspace = WorkspaceFactory::new()
            ->withMembers([[$this->colleague, WorkspaceRole::MEMBER]])
            ->create(['owner' => $this->owner]);
    }

    private function member(User $user): string
    {
        return $this->route('api_workspace_member_get', ['id' => $this->workspace->getId()->toRfc4122(), 'userId' => $user->id()]);
    }

    private function leave(): string
    {
        return $this->route('api_workspace_leave', ['id' => $this->workspace->getId()->toRfc4122()]);
    }

    private function outbox(): OutboxRelay
    {
        return static::getContainer()->get(OutboxRelay::class);
    }

    /** @return list<object> */
    private function queued(): array
    {
        return array_map(static fn (Envelope $envelope): object => $envelope->getMessage(), self::getQueuedMessages('access_signals'));
    }

    /**
     * What reaches the services' exchange once worker-outbox has relayed what the request wrote.
     *
     * @return list<object>
     */
    private function signalled(): array
    {
        $this->outbox()->relayEverythingWaiting();

        return $this->queued();
    }

    #[Test]
    public function removingAMemberShouldSignalTheEndOfTheirMembership(): void
    {
        $this->delete($this->member($this->colleague));
        self::assertResponseStatusCodeSame(204);

        self::assertEquals([new MembershipEnded($this->workspace->getId(), userId: $this->colleague->id())], $this->signalled());
    }

    #[Test]
    public function aSignalShouldLeaveWithTheRequestIdAsItsCorrelationId(): void
    {
        $response = $this->delete($this->member($this->colleague));
        self::assertResponseStatusCodeSame(204);

        $this->outbox()->relayEverythingWaiting();
        $relayed = self::getQueuedMessages('access_signals');
        self::assertCount(1, $relayed);
        /** @var SerializerInterface $serializer */
        $serializer = static::getContainer()->get('messenger.transport.interop_serializer');
        self::assertSame($response->headers->get('X-Request-Id'), $serializer->encode($relayed[0])['headers']['correlation_id'] ?? null);
    }

    #[Test]
    public function aMemberWhoLeavesShouldSignalTheEndOfTheirMembership(): void
    {
        $this->actingAs($this->colleague);

        $this->post($this->leave());
        self::assertResponseStatusCodeSame(204);

        self::assertEquals([new MembershipEnded($this->workspace->getId(), userId: $this->colleague->id())], $this->signalled());
    }

    #[Test]
    public function changingARoleShouldSignalThatTheMembersPermissionsChanged(): void
    {
        $this->put($this->member($this->colleague), ['role' => 'viewer']);
        self::assertResponseStatusCodeSame(200);

        self::assertEquals([new MemberPermissionsChanged($this->workspace->getId(), userId: $this->colleague->id())], $this->signalled());
    }

    #[Test]
    public function givingAMemberTheRoleTheyHaveShouldSignalNothing(): void
    {
        $this->put($this->member($this->colleague), ['role' => 'member']);
        self::assertResponseStatusCodeSame(200);

        self::assertSame([], $this->signalled());
    }

    #[Test]
    public function theLastOwnerRefusedAnotherRoleOrLeavingShouldSignalNothing(): void
    {
        $this->put($this->member($this->owner), ['role' => 'member']);
        self::assertResponseStatusCodeSame(409);

        $this->post($this->leave());
        self::assertResponseStatusCodeSame(409);

        self::assertSame([], $this->signalled());
    }

    /**
     * Removal cannot reach the last owner: only an owner removes, and removing oneself is
     * refused before the change, as here.
     */
    #[Test]
    public function anOwnerRefusedRemovingThemselvesShouldSignalNothing(): void
    {
        $this->delete($this->member($this->owner));
        self::assertResponseStatusCodeSame(409);

        self::assertSame([], $this->signalled());
    }

    #[Test]
    public function aRemovalThatFailsAfterItsSignalIsWrittenShouldSignalNothing(): void
    {
        $failure = static::getContainer()->get(FlushFailureToggle::class);
        $failure->enable();

        $this->delete($this->member($this->colleague));
        self::assertResponseStatusCodeSame(500);

        self::assertSame(1, $failure->outboxRowsAtFailure());
        self::assertSame(0, $this->outbox()->countWaiting());
        self::assertSame([], $this->signalled());
    }

    #[Test]
    public function aRoleChangeThatFailsAfterItsSignalIsWrittenShouldSignalNothing(): void
    {
        $failure = static::getContainer()->get(FlushFailureToggle::class);
        $failure->enable();

        $this->put($this->member($this->colleague), ['role' => 'viewer']);
        self::assertResponseStatusCodeSame(500);

        self::assertSame(1, $failure->outboxRowsAtFailure());
        self::assertSame([], $this->signalled());
    }

    #[Test]
    public function theSignalShouldWaitInTheOutboxUntilItIsRelayed(): void
    {
        $this->delete($this->member($this->colleague));
        self::assertResponseStatusCodeSame(204);

        self::assertSame([], $this->queued());
        self::assertSame(1, $this->outbox()->countWaiting());

        self::assertCount(1, $this->signalled());
        self::assertSame(0, $this->outbox()->countWaiting());
    }
}
