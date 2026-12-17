<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Single-use, time-limited proofs that an address can be read.
 */
final class Version20261216143808 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create identity_email_verifications.';
    }

    public function up(Schema $schema): void
    {
        // No foreign key to identity_users: this is a separate aggregate that
        // refers to a user by identity, not by association.
        $this->addSql('CREATE TABLE identity_email_verifications (user_id UUID NOT NULL, token_hash CHAR(64) NOT NULL, issued_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, expires_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, consumed_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_identity_verifications_user ON identity_email_verifications (user_id, consumed_at)');
        $this->addSql('CREATE UNIQUE INDEX uniq_identity_verifications_token ON identity_email_verifications (token_hash)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE identity_email_verifications');
    }
}
