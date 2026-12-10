<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261210231417 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create the table of the inbox, where the worker records each fact of async it handles.';
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Migration can only be executed safely on PostgreSQL.',
        );

        $this->addSql('CREATE TABLE messenger_inbox (consumer VARCHAR(190) NOT NULL, message_id VARCHAR(190) NOT NULL, handled_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, PRIMARY KEY (consumer, message_id))');
        $this->addSql('CREATE INDEX IDX_45CFA50D705B37276F4B26C ON messenger_inbox (consumer, handled_at)');
    }

    public function down(Schema $schema): void
    {
        $this->abortIf(
            !$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform,
            'Migration can only be executed safely on PostgreSQL.',
        );

        $this->addSql('DROP TABLE messenger_inbox');
    }
}
