<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230110100 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Index the tasks of a workspace by the meeting they come from.';
    }

    // CONCURRENTLY keeps tasks writable while the index is built, and cannot run in a transaction.
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Migration can only be executed safely on PostgreSQL.',
        );

        $this->addSql('CREATE INDEX CONCURRENTLY idx_tasks_workspace_id_origin_meeting_id ON tasks (workspace_id, origin_meeting_id) WHERE (origin_meeting_id IS NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Migration can only be executed safely on PostgreSQL.',
        );

        $this->addSql('DROP INDEX CONCURRENTLY idx_tasks_workspace_id_origin_meeting_id');
    }
}
