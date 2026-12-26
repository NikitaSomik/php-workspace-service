<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261225211423 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the table of invitations to a workspace, with one waiting for an email in a workspace.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Migration can only be executed safely on PostgreSQL.',
        );

        $this->addSql('CREATE TABLE workspace_invitations (id UUID NOT NULL, workspace_id UUID NOT NULL, email VARCHAR(180) NOT NULL, role VARCHAR(20) NOT NULL, inviter_id INT NOT NULL, status VARCHAR(20) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, expires_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (id))');
        $this->addSql("CREATE UNIQUE INDEX uniq_workspace_invitations_workspace_email_waiting ON workspace_invitations (workspace_id, email) WHERE status = 'waiting'");
        $this->addSql('CREATE INDEX idx_workspace_invitations_workspace_created ON workspace_invitations (workspace_id, created_at, id)');
        $this->addSql('ALTER TABLE workspace_invitations ADD CONSTRAINT FK_B371BAB682D40A1F FOREIGN KEY (workspace_id) REFERENCES workspaces (id) ON DELETE CASCADE NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Migration can only be executed safely on PostgreSQL.',
        );

        $this->addSql('ALTER TABLE workspace_invitations DROP CONSTRAINT FK_B371BAB682D40A1F');
        $this->addSql('DROP TABLE workspace_invitations');
    }
}
