<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Doctrine\Type;

use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;
use Stringable;

/**
 * The shared half of every type that stores a validated string value object.
 *
 * The point is not saving thirty lines each time. It is that a value object
 * which validates on the way in has to validate on the way *out* as well:
 * without that, a row edited by hand comes back as an object whose invariants
 * never ran, and the first thing to notice will be something far away.
 *
 * @template T of Stringable
 */
abstract class AbstractStringValueType extends Type
{
    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        // A VARCHAR(20000) is legal in Postgres and misleading everywhere
        // else: a value measured in paragraphs is text, and saying so stops
        // the next person reading a bound into the column that the domain
        // already states.
        return $this->isText()
            ? $platform->getClobTypeDeclarationSQL($column)
            : $platform->getStringTypeDeclarationSQL(['length' => $this->maxLength()] + $column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof Stringable || !is_a($value, $this->valueClass())) {
            throw InvalidType::new($value, static::class, ['null', $this->valueClass()]);
        }

        // Through Stringable rather than ->value: the template is bound to an
        // interface, so this is checked rather than hoped for.
        return (string) $value;
    }

    /**
     * @return T|null
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?object
    {
        if (null === $value) {
            return null;
        }

        if (\is_object($value) && is_a($value, $this->valueClass())) {
            /** @var T $value */
            return $value;
        }

        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, $this->valueClass());
        }

        try {
            return $this->fromString($value);
        } catch (InvalidArgumentException $e) {
            throw ValueNotConvertible::new($value, $this->valueClass(), $e->getMessage(), $e);
        }
    }

    /**
     * @return class-string<T>
     */
    abstract protected function valueClass(): string;

    /**
     * @return T
     */
    abstract protected function fromString(string $value): object;

    abstract protected function maxLength(): int;

    /**
     * Whether the value is long enough to belong in a text column. The length
     * rule still applies — it just lives in the value object alone.
     */
    protected function isText(): bool
    {
        return false;
    }
}
