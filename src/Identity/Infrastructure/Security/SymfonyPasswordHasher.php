<?php

declare(strict_types=1);

namespace App\Identity\Infrastructure\Security;

use App\Identity\Application\Port\PasswordHasher;
use App\Identity\Domain\Model\HashedPassword;
use App\Identity\Domain\Model\PlainPassword;
use SensitiveParameter;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactoryInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;

/**
 * The port's one real implementation. Everything about cost factors, algorithm
 * choice and migration lives on this side of the line; the domain only ever
 * receives a HashedPassword.
 */
final readonly class SymfonyPasswordHasher implements PasswordHasher
{
    private PasswordHasherInterface $hasher;

    public function __construct(PasswordHasherFactoryInterface $factory)
    {
        $this->hasher = $factory->getPasswordHasher(SecurityUser::class);
    }

    public function hash(PlainPassword $plainPassword): HashedPassword
    {
        return HashedPassword::fromHash($this->hasher->hash($plainPassword->value));
    }

    public function verify(HashedPassword $hash, #[SensitiveParameter] string $plainPassword): bool
    {
        return $this->hasher->verify($hash->value, $plainPassword);
    }

    public function needsRehash(HashedPassword $hash): bool
    {
        return $this->hasher->needsRehash($hash->value);
    }
}
