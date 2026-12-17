<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The record that we agreed to receive a photograph, written before the file
 * exists.
 */
final class Version20261217114557 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create catalog_lot_images.';
    }

    public function up(Schema $schema): void
    {
        // An upload goes straight from the browser to the object store and
        // never passes through PHP, so without a row written when the link is
        // handed out there is no way to tell a file we asked for from a file
        // somebody pushed into the bucket.
        //
        // object_key is unique: one row per object, so a replayed request
        // cannot end up with two records pointing at the same bytes.
        $this->addSql('CREATE TABLE catalog_lot_images (lot_id UUID NOT NULL, object_key VARCHAR(255) NOT NULL, content_type VARCHAR(32) NOT NULL, status VARCHAR(16) NOT NULL, position INT NOT NULL, requested_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, settled_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_catalog_lot_images_lot ON catalog_lot_images (lot_id, position)');
        $this->addSql('CREATE UNIQUE INDEX uniq_catalog_lot_images_key ON catalog_lot_images (object_key)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE catalog_lot_images');
    }
}
