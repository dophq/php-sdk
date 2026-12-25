<?php

declare(strict_types=1);

$finder = PhpCsFixer\Finder::create()->in([__DIR__ . '/src', __DIR__ . '/tests'])->append([
    __DIR__ . '/register.php',
    __FILE__,
]);

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(true)
    ->setRules([
        '@PER-CS2.0' => true,
        'declare_strict_types' => true,
        'native_constant_invocation' => ['strict' => false],
        'native_function_invocation' => ['include' => ['@compiler_optimized'], 'strict' => false],
        'no_unused_imports' => true,
        'ordered_imports' => true,
        'phpdoc_trim' => true,
        'single_quote' => true,
        'strict_comparison' => true,
        'strict_param' => true,
    ])
    ->setFinder($finder);
