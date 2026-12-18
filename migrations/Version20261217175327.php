<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The clock of a sale: when it opens, when it ends, and how a late bid moves
 * the end.
 */
final class Version20261217175327 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create auctions.';
    }

    public function up(Schema $schema): void
    {
        // soft_close is one column and not two. The pair is never queried,
        // and two nullable columns would allow a half-set row that every read
        // would have to defend against, with a branch no test could reach.
        //
        // Both indexes exist for sweepers rather than for pages: one asks
        // what is due to open, the other what has run out of time. Status
        // leads in both, because it is the selective half — a handful of
        // live auctions against every auction this house has ever run.
        $this->addSql('CREATE TABLE auctions (lot_id UUID NOT NULL, starts_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, ends_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, soft_close VARCHAR(21) DEFAULT NULL, status VARCHAR(16) NOT NULL, scheduled_at TIMESTAMP(6) WITH TIME ZONE NOT NULL, started_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, closed_at TIMESTAMP(6) WITH TIME ZONE DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX idx_auctions_due ON auctions (status, starts_at)');
        $this->addSql('CREATE INDEX idx_auctions_ending ON auctions (status, ends_at)');
        $this->addSql('CREATE INDEX idx_auctions_lot ON auctions (lot_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE auctions');
    }
}
