<?php

declare(strict_types=1);

namespace App\Tools\PhpStan\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr\New_;
use PhpParser\Node\Name;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * Domain code must not read the system clock.
 *
 * `new DateTimeImmutable()` inside an aggregate turns "this auction closes in
 * 30 seconds" into a test that has to sleep. Time is injected as PSR-20
 * ClockInterface instead. FrozenClock is the deliberate exception.
 *
 * @implements Rule<New_>
 */
final class NoAmbientTimeInDomainRule implements Rule
{
    private const array FORBIDDEN = ['DateTime', 'DateTimeImmutable'];

    private const string ALLOWED_NAMESPACE_PREFIX = 'App\\Shared\\Domain\\Clock';

    public function getNodeType(): string
    {
        return New_::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->class instanceof Name) {
            return [];
        }

        $instantiated = $node->class->toString();
        if (!\in_array($instantiated, self::FORBIDDEN, true)) {
            return [];
        }

        $namespace = $scope->getNamespace();
        if (null === $namespace || !$this->isDomainNamespace($namespace)) {
            return [];
        }

        if (str_starts_with($namespace, self::ALLOWED_NAMESPACE_PREFIX)) {
            return [];
        }

        return [
            RuleErrorBuilder::message(\sprintf(
                'Domain code must not instantiate %s directly. Inject Psr\Clock\ClockInterface and call now().',
                $instantiated,
            ))
                ->identifier('liveAuction.ambientTimeInDomain')
                ->tip('Time is a dependency. See docs/adr/0002 and src/Shared/Domain/Clock.')
                ->build(),
        ];
    }

    private function isDomainNamespace(string $namespace): bool
    {
        return 1 === preg_match('#^App\\\\[A-Za-z]+\\\\Domain(\\\\|$)#', $namespace);
    }
}
