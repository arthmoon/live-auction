<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;

return RectorConfig::configure()
    ->withPaths([__DIR__.'/src', __DIR__.'/tests', __DIR__.'/tools'])
    // No argument and no explicit level set: Rector reads require.php from
    // composer.json and applies what is safe for it. Naming the version twice
    // was how the two got to disagree — the per-version set is deprecated for
    // exactly that reason.
    ->withPhpSets()
    ->withPreparedSets(
        deadCode: true,
        codeQuality: true,
        typeDeclarations: true,
        privatization: true,
        // earlyReturn is gone from Rector: its rules moved into codeQuality,
        // which is already on. Keeping the argument would have been a line
        // that reads like a choice and applies nothing.
    )
    ->withSkip([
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
    ])
    ->withImportNames(importShortClasses: false)
    ->withCache(__DIR__.'/var/rector');
