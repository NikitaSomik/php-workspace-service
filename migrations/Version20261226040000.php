<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226040000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Count the messages of an invitation; one made before got a single message from its inviter.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Migration can only be executed safely on PostgreSQL.',
        );

        $this->addSql('ALTER TABLE workspace_invitations ADD message_count INT');
        $this->addSql('ALTER TABLE workspace_invitations ADD last_message_at TIMESTAMP(0) WITH TIME ZONE');
        $this->addSql('ALTER TABLE workspace_invitations ADD last_sender_id INT');
        $this->addSql('UPDATE workspace_invitations SET message_count = 1, last_message_at = created_at, last_sender_id = inviter_id');
        $this->addSql('ALTER TABLE workspace_invitations ALTER COLUMN message_count SET NOT NULL');
        $this->addSql('ALTER TABLE workspace_invitations ALTER COLUMN last_message_at SET NOT NULL');
        $this->addSql('ALTER TABLE workspace_invitations ALTER COLUMN last_sender_id SET NOT NULL');
        $this->addSql('CREATE INDEX idx_workspace_invitations_sender_message ON workspace_invitations (last_sender_id, last_message_at)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Migration can only be executed safely on PostgreSQL.',
        );

        $this->addSql('DROP INDEX idx_workspace_invitations_sender_message');
        $this->addSql('ALTER TABLE workspace_invitations DROP message_count');
        $this->addSql('ALTER TABLE workspace_invitations DROP last_message_at');
        $this->addSql('ALTER TABLE workspace_invitations DROP last_sender_id');
    }
}
