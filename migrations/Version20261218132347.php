<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * One unfinished auction per lot, enforced where a race cannot get round it.
 */
final class Version20261218132347 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'One unfinished auction per lot.';
    }

    public function up(Schema $schema): void
    {
        // The handler checks before scheduling and refuses politely. This is
        // for two requests that check at the same instant and both find
        // nothing: one of them now fails at the insert instead of producing a
        // lot with two auctions, and eventually two winners.
        //
        // Partial, so that a lot which did not sell can be offered again —
        // closed auctions are history and there may be any number of them.
        $this->addSql('CREATE UNIQUE INDEX uniq_auctions_unfinished_lot ON auctions (lot_id) WHERE ((status)::text <> \'closed\'::text)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX uniq_auctions_unfinished_lot');
    }
}
