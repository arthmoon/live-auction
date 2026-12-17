<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Single-use, one-hour permissions to set a password without knowing the old one.
 */
final class Version20261217013652 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create identity_password_resets.';
    }

    public function up(Schema $schema): void
    {
        // Same shape as identity_email_verifications, and deliberately a
        // separate table: the two look alike today and have already begun to
        // differ (one hour against twenty-four). No foreign key to
        // identity_users, for the same reason as there — a separate aggregate
        // refers to a user by identity, not by association.
        $this->addSql('CREATE TABLE identity_password_resets (user_id UUID NOT NULL, token_hash CHAR(64) NOT NULL, issued_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, expires_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, consumed_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_identity_resets_user ON identity_password_resets (user_id, consumed_at)');
        $this->addSql('CREATE UNIQUE INDEX uniq_identity_resets_token ON identity_password_resets (token_hash)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE identity_password_resets');
    }
}
