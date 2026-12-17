<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine\Type;

use App\Identity\Domain\Model\TokenHash;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

final class TokenHashType extends Type
{
    public const string NAME = 'identity_token_hash';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        // Fixed width: every value is exactly 64 hex characters, and saying so
        // lets the index be as small as it can be.
        return $platform->getStringTypeDeclarationSQL(['length' => TokenHash::LENGTH, 'fixed' => true] + $column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof TokenHash) {
            return $value->value;
        }

        // A bare string here would most likely be the token itself, which is
        // the one value that must never reach this column.
        throw InvalidType::new($value, self::NAME, ['null', TokenHash::class]);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?TokenHash
    {
        if (null === $value || $value instanceof TokenHash) {
            return $value;
        }

        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, TokenHash::class);
        }

        try {
            return TokenHash::fromString($value);
        } catch (InvalidArgumentException $e) {
            throw ValueNotConvertible::new($value, TokenHash::class, $e->getMessage(), $e);
        }
    }
}
