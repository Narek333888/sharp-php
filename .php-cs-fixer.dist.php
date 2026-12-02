<?php

declare(strict_types=1);

// The code style: PER Coding Style 2.0 (PSR-12's successor). `composer cs` checks it, `composer cs-fix` applies it.
return (new PhpCsFixer\Config())
    ->setRules(['@PER-CS2.0' => true, 'no_unused_imports' => true])
    ->setRiskyAllowed(false)
    ->setCacheFile('.php-cs-fixer.cache')
    ->setFinder(
        PhpCsFixer\Finder::create()
            ->in([__DIR__ . '/src', __DIR__ . '/tests'])
            ->exclude('Fixtures')
            ->append([__DIR__ . '/bin/sharp', __FILE__]),
    );
