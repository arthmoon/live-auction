<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * What stands between "the password was right" and "here is a token".
 */
final class Version20261217061148 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create identity_two_factor_challenges.';
    }

    public function up(Schema $schema): void
    {
        // Fourth table of the same shape — a hashed single-use token with an
        // issue time, an expiry and a spend time. They are kept apart because
        // they already differ where it matters: twenty-four hours for proving
        // an address, one hour for setting a password, five minutes for
        // finishing a sign-in.
        $this->addSql('CREATE TABLE identity_two_factor_challenges (user_id UUID NOT NULL, token_hash CHAR(64) NOT NULL, issued_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, expires_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, consumed_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_identity_2fa_challenges_user ON identity_two_factor_challenges (user_id, consumed_at)');
        $this->addSql('CREATE UNIQUE INDEX uniq_identity_2fa_challenges_token ON identity_two_factor_challenges (token_hash)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE identity_two_factor_challenges');
    }
}
