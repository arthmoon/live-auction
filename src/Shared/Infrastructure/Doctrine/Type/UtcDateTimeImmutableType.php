<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Type;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\Type;
use Exception;

/**
 * Every moment this system records, stored the same way: UTC, with the zone,
 * to the microsecond.
 *
 * Doctrine's own datetime_immutable maps to TIMESTAMP(0) WITHOUT TIME ZONE on
 * PostgreSQL. Both halves of that are wrong here.
 *
 * Precision: (0) truncates to the second. The whole subject of this project is
 * what happens between two bids placed in the same second — storing their
 * timestamps as equal would destroy the evidence of the one thing we are
 * building. Discovering that after the bids table has a million rows is a
 * migration nobody enjoys.
 *
 * Zone: WITHOUT TIME ZONE stores wall-clock text and trusts every writer to
 * have meant UTC. One cron job running under a server with a local timezone,
 * and an auction closes an hour early.
 *
 * PostgreSQL-specific by design — ADR 0001 commits to it, and a type that
 * pretends otherwise would be lying for the benefit of a database we will
 * never use.
 */
final class UtcDateTimeImmutableType extends Type
{
    public const string NAME = 'utc_datetime_immutable';

    private ?DateTimeZone $utc = null;

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return 'TIMESTAMP(6) WITH TIME ZONE';
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof DateTimeInterface) {
            throw InvalidType::new($value, self::NAME, ['null', DateTimeInterface::class]);
        }

        return DateTimeImmutable::createFromInterface($value)
            ->setTimezone($this->utc())
            ->format('Y-m-d H:i:s.uP');
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?DateTimeImmutable
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof DateTimeImmutable) {
            return $value->setTimezone($this->utc());
        }

        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, self::NAME);
        }

        try {
            return (new DateTimeImmutable($value))->setTimezone($this->utc());
        } catch (Exception $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    /**
     * Memoised on the instance, not statically: DBAL keeps one object per type
     * in its registry, so an instance property is already process-wide — with
     * none of the global state a static one would add.
     */
    private function utc(): DateTimeZone
    {
        return $this->utc ??= new DateTimeZone('UTC');
    }
}
