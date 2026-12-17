<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The catalogue's tree. Three levels, and the first table outside Identity.
 */
final class Version20261217073621 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create catalog_categories.';
    }

    public function up(Schema $schema): void
    {
        // parent_id is a plain column, not a foreign key to this same table.
        // The tree is read whole, in one query, and a self-referencing
        // constraint would buy ordering rules on delete that a three-level
        // catalogue settles in the domain instead.
        //
        // slug is unique across the whole table rather than among siblings, so
        // that a category keeps its address when it moves.
        $this->addSql('CREATE TABLE catalog_categories (parent_id UUID DEFAULT NULL, name VARCHAR(120) NOT NULL, slug VARCHAR(140) NOT NULL, depth INT NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_catalog_categories_parent ON catalog_categories (parent_id)');
        $this->addSql('CREATE UNIQUE INDEX uniq_catalog_categories_slug ON catalog_categories (slug)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE catalog_categories');
    }
}
