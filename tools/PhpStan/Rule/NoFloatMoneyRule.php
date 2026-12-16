<?php

declare(strict_types=1);

namespace App\Tools\PhpStan\Rule;

use PhpParser\Node;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Stmt\ClassMethod;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\IdentifierRuleError;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;

/**
 * No float ever touches an amount.
 *
 * Any parameter or return type named like money must not be float. Rounding a
 * binary fraction into a bid is how an auction quietly loses a cent per
 * transaction and how nobody can reconcile the day.
 *
 * @implements Rule<ClassMethod>
 */
final class NoFloatMoneyRule implements Rule
{
    private const string MONEY_NAME_PATTERN = '#(amount|price|money|bid|fee|total|sum|balance|increment)#i';

    public function getNodeType(): string
    {
        return ClassMethod::class;
    }

    /**
     * @return list<IdentifierRuleError>
     */
    public function processNode(Node $node, Scope $scope): array
    {
        $errors = [];

        foreach ($node->getParams() as $param) {
            if (!$param->var instanceof Variable || !\is_string($param->var->name)) {
                continue;
            }

            if (1 !== preg_match(self::MONEY_NAME_PATTERN, $param->var->name)) {
                continue;
            }

            if (null === $param->type || 'float' !== $this->typeName($param->type)) {
                continue;
            }

            $errors[] = RuleErrorBuilder::message(\sprintf(
                'Parameter $%s is a monetary value and must not be float. Use App\Shared\Domain\Money\Money or an int of minor units.',
                $param->var->name,
            ))
                ->identifier('liveAuction.floatMoney')
                ->tip('See docs/adr/0002 and src/Shared/Domain/Money/Money.php.')
                ->build();
        }

        return $errors;
    }

    private function typeName(Node $type): ?string
    {
        return $type instanceof Identifier ? $type->toLowerString() : null;
    }
}
