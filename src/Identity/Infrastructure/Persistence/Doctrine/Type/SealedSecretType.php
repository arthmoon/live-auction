<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine\Type;

use App\Identity\Domain\Model\SealedSecret;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

final class SealedSecretType extends Type
{
    public const string NAME = 'identity_sealed_secret';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        // TEXT rather than a sized column: the length is the cipher's business,
        // and a VARCHAR(n) chosen today is a truncated secret the day the
        // sealing changes.
        return $platform->getClobTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof SealedSecret) {
            return $value->value;
        }

        // A bare string here would most likely be an unsealed secret.
        throw InvalidType::new($value, self::NAME, ['null', SealedSecret::class]);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?SealedSecret
    {
        if (null === $value || $value instanceof SealedSecret) {
            return $value;
        }

        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, SealedSecret::class);
        }

        try {
            return SealedSecret::fromString($value);
        } catch (InvalidArgumentException $e) {
            throw ValueNotConvertible::new($value, SealedSecret::class, $e->getMessage(), $e);
        }
    }
}
