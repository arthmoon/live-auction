<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * An auction carries the terms it is run on: seller, starting price, reserve,
 * and the house's bid increment.
 */
final class Version20261221020545 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the terms of sale to auctions.';
    }

    public function up(Schema $schema): void
    {
        // Auctions scheduled before this had no seller and no price, and
        // there is no honest value to give them: a made-up seller is worse
        // than no row. They are removed.
        //
        // That is only acceptable because nothing is deployed. The rows that
        // exist are the ones test scripts left in development databases.
        // From the first deployment on, a change like this has to be done in
        // steps — add the columns nullable, fill them, then forbid NULL —
        // and this migration must not be taken as the pattern.
        $this->addSql('DELETE FROM auctions');

        $this->addSql('ALTER TABLE auctions ADD seller_id UUID NOT NULL');
        $this->addSql('ALTER TABLE auctions ADD starting_price_minor INT NOT NULL');
        $this->addSql('ALTER TABLE auctions ADD reserve_price_minor INT DEFAULT NULL');
        $this->addSql('ALTER TABLE auctions ADD bid_increment_minor INT NOT NULL');
        $this->addSql('ALTER TABLE auctions ADD currency VARCHAR(3) NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE auctions DROP seller_id');
        $this->addSql('ALTER TABLE auctions DROP starting_price_minor');
        $this->addSql('ALTER TABLE auctions DROP reserve_price_minor');
        $this->addSql('ALTER TABLE auctions DROP bid_increment_minor');
        $this->addSql('ALTER TABLE auctions DROP currency');
    }
}
