<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Type;

use App\Shared\Domain\Identity\AggregateId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\ConversionException;
use Doctrine\DBAL\Types\Type;

/**
 * Lets a typed identifier be stored as a plain uuid column without the domain
 * ever hearing about Doctrine.
 *
 * One subclass per id type, which is the point: the database round-trip is what
 * usually erodes typed ids back into strings, and this is where that erosion
 * would happen.
 *
 * @template T of AggregateId
 */
abstract class AbstractAggregateIdType extends Type
{
    /**
     * @return class-string<T>
     */
    abstract protected function idClass(): string;

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getGuidTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue($value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (\is_string($value)) {
            return $value;
        }

        if (!$value instanceof AggregateId) {
            throw ConversionException::conversionFailedInvalidType($value, $this->getName(), ['null', AggregateId::class]);
        }

        return $value->value;
    }

    /**
     * @return T|null
     */
    public function convertToPHPValue($value, AbstractPlatform $platform): ?AggregateId
    {
        if (null === $value) {
            return null;
        }

        $class = $this->idClass();

        return $class::fromString((string) $value);
    }

    public function requiresSQLCommentHint(AbstractPlatform $platform): bool
    {
        return true;
    }
}
