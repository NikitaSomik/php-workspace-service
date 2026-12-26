<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use Doctrine\ORM\Event\PostLoadEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Event\PreUpdateEventArgs;

/**
 * Plays a second request in a transaction of its own connection, in the middle of the first one:
 * after it has loaded an entity of the given class, or as it is about to insert or update one.
 */
final class RivalRequest
{
    private const string LOCK_NOT_AVAILABLE = '55P03';

    /** @var class-string|null */
    private ?string $afterLoading = null;
    /** @var class-string|null */
    private ?string $beforeSaving = null;
    /** @var class-string|null */
    private ?string $beforeUpdating = null;
    /** @var (\Closure(Connection): void)|null */
    private ?\Closure $transaction = null;
    private ?bool $succeeded = null;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    /**
     * @param class-string               $entity
     * @param \Closure(Connection): void $transaction
     */
    public function runAfterLoading(string $entity, \Closure $transaction): void
    {
        $this->afterLoading = $entity;
        $this->transaction = $transaction;
    }

    /**
     * @param class-string               $entity
     * @param \Closure(Connection): void $transaction
     */
    public function runBeforeSaving(string $entity, \Closure $transaction): void
    {
        $this->beforeSaving = $entity;
        $this->transaction = $transaction;
    }

    /**
     * @param class-string               $entity
     * @param \Closure(Connection): void $transaction
     */
    public function runBeforeUpdating(string $entity, \Closure $transaction): void
    {
        $this->beforeUpdating = $entity;
        $this->transaction = $transaction;
    }

    /** Null while it has not run; false when the first request held the lock it asked for. */
    public function succeeded(): ?bool
    {
        return $this->succeeded;
    }

    public function postLoad(PostLoadEventArgs $args): void
    {
        if (null !== $this->afterLoading && $args->getObject() instanceof $this->afterLoading) {
            $this->run();
        }
    }

    public function prePersist(PrePersistEventArgs $args): void
    {
        if (null !== $this->beforeSaving && $args->getObject() instanceof $this->beforeSaving) {
            $this->run();
        }
    }

    public function preUpdate(PreUpdateEventArgs $args): void
    {
        if (null !== $this->beforeUpdating && $args->getObject() instanceof $this->beforeUpdating) {
            $this->run();
        }
    }

    private function run(): void
    {
        $transaction = $this->transaction;
        $this->afterLoading = null;
        $this->beforeSaving = null;
        $this->beforeUpdating = null;
        $this->transaction = null;

        if (null === $transaction) {
            return;
        }

        $rival = DriverManager::getConnection($this->connection->getParams());
        // The first request is paused inside this callback, so a wait would never end.
        $rival->executeStatement("SET lock_timeout = '200ms'");

        try {
            $rival->transactional($transaction);
            $this->succeeded = true;
        } catch (DriverException $e) {
            if (self::LOCK_NOT_AVAILABLE !== $e->getSQLState()) {
                throw $e;
            }
            $this->succeeded = false;
        } finally {
            $rival->close();
        }
    }
}
