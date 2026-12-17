<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Why a photograph was turned away, kept after the bytes are gone.
 */
final class Version20261217142635 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add catalog_lot_images.refusal.';
    }

    public function up(Schema $schema): void
    {
        // The validator deletes the object it refused, so the row is the only
        // thing left that can answer the seller asking why. status alone says
        // "refused" and nothing more.
        //
        // Nullable because every row that is not refused has no reason, and
        // because the rows already in the table were written before this
        // column existed.
        $this->addSql('ALTER TABLE catalog_lot_images ADD refusal VARCHAR(16) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE catalog_lot_images DROP refusal');
    }
}
