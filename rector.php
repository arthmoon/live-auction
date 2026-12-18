<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\DeadCode\Rector\ClassMethod\RemoveUnusedPublicMethodParameterRector;
use Rector\Php81\Rector\Property\ReadOnlyPropertyRector;
use Rector\Php82\Rector\Class_\ReadOnlyClassRector;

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

        // The same shape of mistake, a second time: correct by syntax, wrong
        // by effect. No PHP here reassigns OutboxMessage::$seq, so Rector
        // made it readonly, then made the whole class readonly. But Doctrine
        // assigns the database-generated key by reflection after the insert,
        // into an object whose constructor already set it — and a readonly
        // property initialised once cannot be written again. Every flush that
        // carried an event threw.
        //
        // With attribute mapping Rector would have known. The mapping is XML
        // on purpose, so it has to be told.
        ReadOnlyPropertyRector::class => [
            __DIR__ . '/src/Shared/Infrastructure/Outbox/OutboxMessage.php',
        ],
        ReadOnlyClassRector::class => [
            __DIR__ . '/src/Shared/Infrastructure/Outbox/OutboxMessage.php',
        ],
    ])
    ->withImportNames(importShortClasses: false)
    ->withCache(__DIR__.'/var/rector');
