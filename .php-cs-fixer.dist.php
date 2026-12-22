<?php

declare(strict_types=1);

use PhpCsFixer\Runner\Parallel\ParallelConfigFactory;

$finder = new PhpCsFixer\Finder()
    ->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/config', __DIR__ . '/public', __DIR__ . '/scripts', __DIR__ . '/benchmarks', __DIR__ . '/bin'])
    ->name('*.php')
    ->name(['generator', 'importer', 'relay']);

// The same rules as slimfony/core.
return new PhpCsFixer\Config()
    ->setRiskyAllowed(true)
    // the newest php-cs-fixer knows the syntax up to PHP 8.5; the code uses 8.6 syntax only where 8.5's parser reads it too
    ->setUnsupportedPhpVersionAllowed(true)
    ->setParallelConfig(ParallelConfigFactory::detect())
    ->setRules([
        '@PER-CS3x0' => true,
        '@PER-CS3x0:risky' => true,
        '@PHP8x5Migration' => true,
        '@PHP8x5Migration:risky' => true,
        '@PHPUnit11x0Migration:risky' => true,
        'declare_strict_types' => true,
        'final_class' => true,
        'strict_comparison' => true,
        'strict_param' => true,
        'yoda_style' => true,
        'static_lambda' => true,
        'void_return' => true,
        'modernize_strpos' => true,
        'no_unused_imports' => true,
        'ordered_imports' => ['sort_algorithm' => 'alpha', 'imports_order' => ['class', 'function', 'const']],
        'global_namespace_import' => ['import_classes' => false, 'import_constants' => false, 'import_functions' => false],
        'fully_qualified_strict_types' => true,
        'native_function_invocation' => ['include' => ['@compiler_optimized'], 'scope' => 'namespaced', 'strict' => true],
        'native_constant_invocation' => ['scope' => 'namespaced', 'strict' => true],
        'no_superfluous_phpdoc_tags' => ['allow_mixed' => true, 'remove_inheritdoc' => true],
        'no_useless_else' => true,
        'no_useless_return' => true,
        'no_empty_phpdoc' => true,
        'no_redundant_readonly_property' => true,
        'self_accessor' => true,
        'php_unit_strict' => true,
        'php_unit_test_case_static_method_calls' => ['call_type' => 'self'],
        'php_unit_construct' => true,
        'php_unit_dedicate_assert' => true,
        'php_unit_set_up_tear_down_visibility' => true,
        'php_unit_test_annotation' => ['style' => 'prefix'],
        'array_push' => true,
        'combine_nested_dirname' => true,
        'dir_constant' => true,
        'ereg_to_preg' => true,
        'is_null' => true,
        'logical_operators' => true,
        'no_alias_functions' => ['sets' => ['@all']],
        'no_unreachable_default_argument_value' => true,
        'pow_to_exponentiation' => true,
        'random_api_migration' => ['replacements' => ['mt_rand' => 'random_int', 'rand' => 'random_int']],
        'set_type_to_cast' => true,
        'ternary_to_null_coalescing' => true,
        // an arrow function is not a constant expression: the default closures of parameters must stay static functions
        'use_arrow_functions' => false,
    ])
    ->setFinder($finder);
