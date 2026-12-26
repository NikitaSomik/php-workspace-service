<?php

declare(strict_types=1);

namespace App\Workspace\Entity;

use App\Workspace\Contract\WorkspacePermission;
use App\Workspace\Enum\WorkspaceRole;
use App\Workspace\Exception\LastOwnerException;
use App\Workspace\Exception\MemberAlreadyExistsException;
use App\Workspace\Exception\MemberNotFoundException;
use App\Workspace\Repository\WorkspaceRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Uid\Uuid;

#[ORM\Entity(repositoryClass: WorkspaceRepository::class)]
#[ORM\Table(name: 'workspaces')]
class Workspace
{
    public const int NAME_MAX_LENGTH = 100;

    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private Uuid $id;

    #[ORM\Column(length: self::NAME_MAX_LENGTH)]
    private string $name;

    #[ORM\Column(type: Types::DATETIMETZ_IMMUTABLE)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(options: ['default' => false])]
    private bool $personal = false;

    /** @var Collection<int, Membership> */
    #[ORM\OneToMany(targetEntity: Membership::class, mappedBy: 'workspace', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['joinedAt' => 'ASC', 'id' => 'ASC'])]
    private Collection $members;

    public function __construct(Uuid $id, string $name, int $ownerId, \DateTimeImmutable $at)
    {
        $this->id = $id;
        $this->name = trim($name);
        $this->createdAt = $at;
        $this->members = new ArrayCollection([new Membership($this, $ownerId, WorkspaceRole::OWNER, $at)]);
    }

    /** The workspace every user gets at registration; its name proves nothing, it can be renamed. */
    public static function personal(Uuid $id, string $name, int $ownerId, \DateTimeImmutable $at): self
    {
        $workspace = new self($id, $name, $ownerId, $at);
        $workspace->personal = true;

        return $workspace;
    }

    public function isPersonal(): bool
    {
        return $this->personal;
    }

    public function getId(): Uuid
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function rename(string $name): void
    {
        $this->name = trim($name);
    }

    /** @return list<Membership> */
    public function getMembers(): array
    {
        return $this->members->getValues();
    }

    public function roleOf(int $userId): ?WorkspaceRole
    {
        return $this->membershipOf($userId)?->getRole();
    }

    /** @return list<WorkspacePermission> empty for someone who is not a member */
    public function permissionsOf(int $userId): array
    {
        $role = $this->roleOf($userId);

        return null === $role ? [] : $role->permissions();
    }

    public function memberCan(int $userId, WorkspacePermission $permission): bool
    {
        $role = $this->roleOf($userId);

        return null !== $role && $role->can($permission);
    }

    public function addMember(int $userId, WorkspaceRole $role, \DateTimeImmutable $at): Membership
    {
        if (null !== $this->membershipOf($userId)) {
            throw new MemberAlreadyExistsException();
        }

        $membership = new Membership($this, $userId, $role, $at);
        $this->members->add($membership);

        return $membership;
    }

    public function getMember(int $userId): Membership
    {
        $membership = $this->membershipOf($userId);

        if (null === $membership) {
            throw new MemberNotFoundException();
        }

        return $membership;
    }

    public function changeRole(int $userId, WorkspaceRole $role): Membership
    {
        $membership = $this->getMember($userId);

        if (WorkspaceRole::OWNER !== $role && $this->isLastOwner($membership)) {
            throw new LastOwnerException();
        }

        $membership->changeRole($role);

        return $membership;
    }

    public function removeMember(int $userId): Membership
    {
        $membership = $this->getMember($userId);

        if ($this->isLastOwner($membership)) {
            throw new LastOwnerException();
        }

        $this->members->removeElement($membership);

        return $membership;
    }

    private function membershipOf(int $userId): ?Membership
    {
        foreach ($this->members as $membership) {
            if ($membership->getUserId() === $userId) {
                return $membership;
            }
        }

        return null;
    }

    private function isLastOwner(Membership $membership): bool
    {
        if (WorkspaceRole::OWNER !== $membership->getRole()) {
            return false;
        }

        foreach ($this->members as $other) {
            if ($other !== $membership && WorkspaceRole::OWNER === $other->getRole()) {
                return false;
            }
        }

        return true;
    }
}
