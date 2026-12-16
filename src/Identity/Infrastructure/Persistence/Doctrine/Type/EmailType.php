<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine\Type;

use App\Identity\Domain\Model\Email;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\Type;
use InvalidArgumentException;

final class EmailType extends Type
{
    public const string NAME = 'identity_email';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getStringTypeDeclarationSQL(['length' => Email::MAX_LENGTH] + $column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof Email) {
            return $value->value;
        }

        throw InvalidType::new($value, self::NAME, ['null', Email::class]);
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?Email
    {
        if (null === $value || $value instanceof Email) {
            return $value;
        }

        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, Email::class);
        }

        try {
            return Email::fromString($value);
        } catch (InvalidArgumentException $e) {
            // A row that cannot become an Email means the column was written by
            // something that bypassed the type. Better to fail loudly here than
            // to hand the domain a value it has already declared impossible.
            throw ValueNotConvertible::new($value, Email::class, $e->getMessage(), $e);
        }
    }
}
