<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261230110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep with a task what was said in a meeting and led to it.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Migration can only be executed safely on PostgreSQL.',
        );

        $this->addSql('ALTER TABLE tasks ADD origin_meeting_id UUID DEFAULT NULL, ADD origin_user_id INT DEFAULT NULL, ADD origin_said_at TIMESTAMP(3) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Migration can only be executed safely on PostgreSQL.',
        );

        $this->addSql('ALTER TABLE tasks DROP origin_meeting_id, DROP origin_user_id, DROP origin_said_at');
    }
}
