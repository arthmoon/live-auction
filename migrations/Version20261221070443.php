<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Bidding: what the next bid has to beat on the auction's row, and the record
 * of every bid in a table of its own.
 */
final class Version20261221070443 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add bidding to auctions; create auction_bids.';
    }

    public function up(Schema $schema): void
    {
        // The unique (auction_id, sequence) is the check that the row lock did
        // its job: if two bids are ever decided at once, they both think they
        // are the same number, and the second is stopped here.
        $this->addSql('CREATE TABLE auction_bids (auction_id UUID NOT NULL, bidder_id UUID NOT NULL, amount_minor INT NOT NULL, currency VARCHAR(3) NOT NULL, sequence INT NOT NULL, placed_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_auction_bids_sequence ON auction_bids (auction_id, sequence)');
        $this->addSql('ALTER TABLE auctions ADD current_price_minor INT DEFAULT NULL');
        $this->addSql('ALTER TABLE auctions ADD leader_id UUID DEFAULT NULL');
        // Added with a default and the default then dropped, rather than
        // added bare: a NOT NULL column with no default fails on any table
        // that already has rows. The last migration here emptied this table
        // to get round exactly that, which was acceptable once and is not
        // the way to do it — this is. Every existing auction has had no bids.
        $this->addSql('ALTER TABLE auctions ADD bid_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE auctions ALTER bid_count DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE auction_bids');
        $this->addSql('ALTER TABLE auctions DROP current_price_minor');
        $this->addSql('ALTER TABLE auctions DROP leader_id');
        $this->addSql('ALTER TABLE auctions DROP bid_count');
    }
}
