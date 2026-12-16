<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The first table in the project.
 */
final class Version20261216083748 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create identity_users: accounts that can sign in.';
    }

    public function up(Schema $schema): void
    {
        // registered_at is TIMESTAMP(6) WITH TIME ZONE, not Doctrine's default
        // TIMESTAMP(0) WITHOUT TIME ZONE: this project is about what happens
        // between two bids in the same second, and about auctions that close at
        // an exact instant. Second precision and an implied zone lose both.
        $this->addSql('CREATE TABLE identity_users (email VARCHAR(320) NOT NULL, password_hash VARCHAR(255) NOT NULL, role VARCHAR(16) NOT NULL, status VARCHAR(16) NOT NULL, registered_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_identity_users_status ON identity_users (status)');
        $this->addSql('CREATE UNIQUE INDEX uniq_identity_users_email ON identity_users (email)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE identity_users');
    }
}
