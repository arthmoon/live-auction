<?php

declare(strict_types=1);

use Rector\CodeQuality\Rector\Identical\FlipTypeControlToUseExclusiveTypeRector;
use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;
use Rector\Php84\Rector\MethodCall\NewMethodCallWithoutParenthesesRector;
use Rector\Set\ValueObject\LevelSetList;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src', __DIR__.'/tests', __DIR__.'/tools'])
    ->withPhpSets(php84: true)
    ->withSets([LevelSetList::UP_TO_PHP_84])
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        privatization: true,
        earlyReturn: true,
    )
    ->withSkip([
        // Deptrac 2.0.4 parses with its own bundled nikic/php-parser v4, which
        // does not know PHP 8.4. When this rule rewrote `(new X())->y()` to
        // `new X()->y()`, deptrac stopped being able to read those files — and
        // said nothing useful: it printed "Syntax Error" and still exited 0, so
        // the architecture gate went blind while the build stayed green.
        //
        // The parser of the strictest gate is the syntax floor for the whole
        // repository. One style everywhere beats "modern in src/, old in the
        // files deptrac happens to read".
        //
        // Escape hatch, if the floor ever gets expensive: replace deptrac with
        // PHPat, which runs inside PHPStan and so shares its parser. See
        // docs/adr/0010.
        NewMethodCallWithoutParenthesesRector::class,

        // Not on message handlers. The parameter of __invoke() is how
        // Messenger decides which handler a message goes to, so a handler
        // whose message carries no data has a parameter it never reads — and
        // deleting it is correct by syntax and wrong by effect: the handler
        // stops being found, at runtime, with nothing failing at build time.
        //
        // Caught by PHPStan only because the tests call the handler directly.
        // Without that, `make fix` would have quietly broken the query bus.
        RemoveUnusedPublicMethodParameterRector::class => [
            __DIR__ . '/src/*/Application/Command/*Handler.php',
            __DIR__ . '/src/*/Application/Query/*Handler.php',
        ],

        // "Not yet consumed" is a question about state, not about type.
        // `null !== $this->consumedAt` says exactly that; `$this->consumedAt
        // instanceof DateTimeImmutable` makes the reader translate it back.
        // The rule earns its keep narrowing unions in signatures; we have none.
        FlipTypeControlToUseExclusiveTypeRector::class,
    ])
    ->withImportNames(importShortClasses: false)
    ->withCache(__DIR__.'/var/rector');
