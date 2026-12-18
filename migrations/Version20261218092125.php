<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * What Auction has heard from Catalog about which lots may be sold.
 */
final class Version20261218092125 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create auction_lot_clearances.';
    }

    public function up(Schema $schema): void
    {
        // One row per lot, and a withdrawal updates the row rather than
        // deleting it. as_of is when the last thing heard actually happened;
        // an event that is not newer is ignored, and a deleted row would have
        // nothing to compare a late approval against.
        //
        // No foreign key to catalog_lots, on purpose. The two tables belong
        // to different contexts, and a constraint between them would be the
        // database knowing something the code is forbidden to.
        $this->addSql('CREATE TABLE auction_lot_clearances (cleared BOOLEAN NOT NULL, as_of TIMESTAMP(6) WITH TIME ZONE NOT NULL, lot_id UUID NOT NULL, PRIMARY KEY (lot_id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE auction_lot_clearances');
    }
}
