<?php

declare(strict_types=1);

$finder = (new PhpCsFixer\Finder())
    ->in([__DIR__.'/src', __DIR__.'/tests', __DIR__.'/tools'])
    ->append([__DIR__.'/public/index.php']);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS2.0' => true,
        '@PHP84Migration' => true,
        '@PHPUnit100Migration:risky' => true,

        // ADR 0010: парсер deptrac — синтаксический пол репозитория, поэтому
        // скобки у `new` остаются. @PHP84Migration по умолчанию их снимает;
        // здесь мы не просто сохраняем их, а требуем — правило из ADR
        // становится исполняемым, а не договорённостью.
        'new_expression_parentheses' => ['use_parentheses' => true],

        'declare_strict_types' => true,
        'strict_param' => true,
        'strict_comparison' => true,
        'native_function_invocation' => ['include' => ['@compiler_optimized'], 'scope' => 'namespaced'],
        'global_namespace_import' => ['import_classes' => true, 'import_constants' => false, 'import_functions' => false],
        'ordered_imports' => ['sort_algorithm' => 'alpha'],
        'no_unused_imports' => true,
        'php_unit_strict' => true,
        'void_return' => true,
    ])
    ->setFinder($finder)
    ->setCacheFile('var/.php-cs-fixer.cache');
