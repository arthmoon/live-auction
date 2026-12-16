<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine\Type;

use App\Identity\Domain\Model\HashedPassword;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

final class HashedPasswordType extends Type
{
    public const string NAME = 'identity_hashed_password';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getStringTypeDeclarationSQL(['length' => 255] + $column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof HashedPassword) {
            return $value->value;
        }

        // Accepting a bare string here would reintroduce exactly the mistake
        // HashedPassword exists to prevent: a plaintext password written to the
        // hash column, with nothing to notice.
        throw InvalidType::new($value, self::NAME, ['null', HashedPassword::class]);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?HashedPassword
    {
        if (null === $value || $value instanceof HashedPassword) {
            return $value;
        }

        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, HashedPassword::class);
        }

        try {
            return HashedPassword::fromHash($value);
        } catch (InvalidArgumentException $e) {
            throw ValueNotConvertible::new($value, HashedPassword::class, $e->getMessage(), $e);
        }
    }
}
