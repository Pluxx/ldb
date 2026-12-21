<?php

declare(strict_types=1);

// PER Coding Style 2.0, kept compatible with PHP 7.4: trailing commas only where 7.4 allows them
// (no trailing comma in parameter lists, closure `use` lists or `match`, which need PHP 8.0).
$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/public', __DIR__ . '/config', __DIR__ . '/tests'])
    ->append([__DIR__ . '/index.php', __FILE__])
    ->name('*.php');

return (new PhpCsFixer\Config())
    ->setRiskyAllowed(false)
    ->setRules([
        '@PER-CS2.0' => true,
        'trailing_comma_in_multiline' => ['elements' => ['arrays', 'arguments', 'array_destructuring']],
    ])
    ->setFinder($finder);
