<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Persistence\Doctrine\Type;

use App\Identity\Domain\Model\RecoveryCodes;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\Type;
use JsonException;

/**
 * The whole set in one JSONB column rather than a child table.
 *
 * They are never queried, never counted in SQL, never read without the
 * aggregate they belong to, and there are exactly ten. A second table would buy
 * a join and a lifecycle to keep in step for no question it can answer.
 */
final class RecoveryCodesType extends Type
{
    public const string NAME = 'identity_recovery_codes';

    public function getSQLDeclaration(array $column, AbstractPlatform $platform): string
    {
        return $platform->getJsonTypeDeclarationSQL($column);
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof RecoveryCodes) {
            throw InvalidType::new($value, self::NAME, ['null', RecoveryCodes::class]);
        }

        try {
            return json_encode($value->toArray(), JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?RecoveryCodes
    {
        if (null === $value || $value instanceof RecoveryCodes) {
            return $value;
        }

        if (!\is_string($value)) {
            throw ValueNotConvertible::new($value, RecoveryCodes::class);
        }

        try {
            /** @var array<string, ?string> $decoded */
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw ValueNotConvertible::new($value, RecoveryCodes::class, $e->getMessage(), $e);
        }

        return RecoveryCodes::fromArray($decoded);
    }
}
