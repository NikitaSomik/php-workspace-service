<?php

declare(strict_types=1);

namespace App\Fixtures\Workspace;

use App\Auth\Entity\User;
use App\Fixtures\Auth\UserFactory;
use App\Workspace\Entity\Invitation;
use App\Workspace\Entity\Workspace;
use App\Workspace\Enum\WorkspaceRole;
use App\Workspace\ValueObject\InvitationToken;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

use function Zenstruck\Foundry\lazy;

/**
 * @extends PersistentObjectFactory<Invitation>
 */
final class InvitationFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Invitation::class;
    }

    protected function defaults(): array|callable
    {
        return [
            'workspace' => lazy(static fn (): Workspace => WorkspaceFactory::createOne()),
            'email' => self::faker()->unique()->regexify('[a-z]{5,9}\\.[a-z]{5,9}@example\\.com'),
            'role' => WorkspaceRole::MEMBER,
            // Created at once, not together with the invitation: the invitation names its inviter by id.
            'inviter' => lazy(static fn (): User => UserFactory::createOne()),
            'createdAt' => new \DateTimeImmutable(),
        ];
    }

    public function expired(): static
    {
        return $this->with(['createdAt' => new \DateTimeImmutable('-8 days')]);
    }

    public function withLink(string $token): static
    {
        return $this->afterInstantiate(static function (Invitation $invitation) use ($token): void {
            $invitation->replaceLink(InvitationToken::fromPlain($token));
        });
    }

    #[\Override]
    protected function initialize(): static
    {
        return $this->instantiateWith(static function (array $attributes): Invitation {
            /** @var array{workspace: Workspace, email: string, role: WorkspaceRole, inviter: User, createdAt: \DateTimeImmutable} $attributes */
            $inviterId = $attributes['inviter']->id();

            return new Invitation(
                id: Uuid::v7(),
                workspace: $attributes['workspace'],
                email: $attributes['email'],
                role: $attributes['role'],
                inviterId: $inviterId,
                createdAt: $attributes['createdAt'],
            );
        });
    }
}
