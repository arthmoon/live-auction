<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Type;

use App\Shared\Domain\Identity\AggregateId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

/**
 * Lets a typed identifier be stored as a plain uuid column without the domain
 * ever hearing about Doctrine.
 *
 * One subclass per id type, which is the point. The database round-trip is
 * where typed ids usually erode back into strings: something has to turn the
 * column into an object again, and if that something is generic, it hands back
 * a string and every signature downstream quietly widens.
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

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof AggregateId) {
            return $value->value;
        }

        if (\is_string($value)) {
            return $value;
        }

        throw InvalidType::new($value, $this->idClass(), ['null', 'string', AggregateId::class]);
    }

    /**
     * @return T|null
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?AggregateId
    {
        if (null === $value || $value instanceof AggregateId) {
            /** @var T|null $value */
            return $value;
        }

        $class = $this->idClass();

        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, $class);
        }

        try {
            return $class::fromString($value);
        } catch (InvalidArgumentException $e) {
            throw ValueNotConvertible::new($value, $class, $e->getMessage(), $e);
        }
    }
}
