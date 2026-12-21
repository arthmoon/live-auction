<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Answers already given, kept so that a request sent twice gets the same one.
 *
 * Written by hand: the table is used through SQL, not mapped, and is left out
 * of schema comparisons (doctrine.yaml, schema_filter).
 */
final class Version20261221090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create idempotency_keys.';
    }

    public function up(Schema $schema): void
    {
        // The primary key is the mechanism. A second request with the same
        // key inserts into it and waits there until the first one's
        // transaction ends.
        //
        // response_status and response_body are nullable only because the
        // row is inserted before the work is done and completed after, in one
        // transaction. Nobody else can see it in between.
        //
        // The body is text, not jsonb: a replay has to be the same bytes, and
        // jsonb would hand the keys back in an order of its own.
        $this->addSql('CREATE TABLE idempotency_keys (
            owner VARCHAR(64) NOT NULL,
            idempotency_key VARCHAR(255) NOT NULL,
            fingerprint CHAR(64) NOT NULL,
            response_status SMALLINT DEFAULT NULL,
            response_body TEXT DEFAULT NULL,
            created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL,
            PRIMARY KEY (owner, idempotency_key)
        )');

        // For the expiry that is still to be written: keys are a day's
        // insurance, not a permanent record.
        $this->addSql('CREATE INDEX idx_idempotency_keys_created ON idempotency_keys (created_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE idempotency_keys');
    }
}
