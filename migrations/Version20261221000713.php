<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * The terms a lot was approved on, kept next to the fact that it was approved.
 */
final class Version20261221000713 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add auction_lot_clearances.terms.';
    }

    public function up(Schema $schema): void
    {
        // One column for seller, starting price, currency and reserve. Nothing
        // ever looks a clearance up by its price, and four nullable columns
        // would be four chances to hold half a set of terms.
        $this->addSql('ALTER TABLE auction_lot_clearances ADD terms TEXT DEFAULT NULL');

        // A lot can only be sold on terms, and the rows written before this
        // have none: the approval event did not carry them yet. They stop
        // counting as cleared rather than being deleted — the lot becomes
        // sellable again the next time it is approved, which is also the
        // only honest source for what its terms are.
        $this->addSql('UPDATE auction_lot_clearances SET cleared = false WHERE terms IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE auction_lot_clearances DROP terms');
    }
}
