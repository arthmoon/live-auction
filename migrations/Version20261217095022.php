<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Lots, from a seller's draft to something an auction can schedule.
 */
final class Version20261217095022 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create catalog_lots.';
    }

    public function up(Schema $schema): void
    {
        // The price is two columns, not one opaque value: a Money kept as a
        // single string cannot answer "lots under five hundred" in SQL, and a
        // catalogue of an auction will be asked that. INT rather than BIGINT
        // caps a lot at 21,474,836.47 in its currency — a ceiling this house
        // can live with, and a decision rather than an accident.
        //
        // No foreign keys: seller_id belongs to another bounded context
        // entirely, and category_id is referenced by identity like everything
        // else here.
        $this->addSql('CREATE TABLE catalog_lots (seller_id UUID NOT NULL, category_id UUID NOT NULL, title VARCHAR(200) NOT NULL, description TEXT NOT NULL, starting_price_minor INT NOT NULL, reserve_price_minor INT DEFAULT NULL, currency VARCHAR(3) NOT NULL, status VARCHAR(16) NOT NULL, created_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, submitted_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, decided_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, rejection_reason TEXT DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_catalog_lots_seller ON catalog_lots (seller_id, created_at)');
        $this->addSql('CREATE INDEX idx_catalog_lots_status ON catalog_lots (status, submitted_at)');
        $this->addSql('CREATE INDEX idx_catalog_lots_category ON catalog_lots (category_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE catalog_lots');
    }
}
