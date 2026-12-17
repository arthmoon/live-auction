<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One account's TOTP secret, sealed, with the recovery codes that stand in for
 * a lost phone.
 */
final class Version20261217021505 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create identity_two_factors.';
    }

    public function up(Schema $schema): void
    {
        // sealed_secret is TEXT rather than a sized column: the length belongs
        // to the cipher, and a VARCHAR(n) picked today is a truncated secret
        // the day the sealing changes.
        //
        // recovery_codes is one JSON document rather than a child table. The
        // ten codes are never queried, never counted in SQL and never read
        // without the row they belong to.
        //
        // No foreign key to identity_users, for the same reason as the other
        // two: a separate aggregate refers to a user by identity.
        // failed_attempts and locked_until are the throttle: consecutive wrong
        // codes, and the moment the account stops refusing them again.
        $this->addSql('CREATE TABLE identity_two_factors (user_id UUID NOT NULL, sealed_secret TEXT NOT NULL, confirmed_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, last_accepted_step INT DEFAULT NULL, recovery_codes JSON NOT NULL, failed_attempts INT NOT NULL, locked_until TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id))');

        // Unique, not merely indexed: TOTP is the only method, so a second row
        // would be a second phone nobody asked for.
        $this->addSql('CREATE UNIQUE INDEX uniq_identity_two_factors_user ON identity_two_factors (user_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE identity_two_factors');
    }
}
