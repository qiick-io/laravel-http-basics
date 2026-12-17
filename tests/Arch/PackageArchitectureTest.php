<?php

declare(strict_types=1);

/**
 * Package-only architecture rules. Naming, suffixes, strict types and readonly
 * DTOs are the shared qiick rules in NamingArchitectureTest.php (configured in
 * naming-architecture.php).
 */
arch('the Laravel namespace only holds the service provider')
    ->expect('Qiick\HttpBasics\Laravel')
    ->toHaveSuffix('ServiceProvider');

it('gives every class a role suffix or a recorded exception', function (): void {
    /** @var array{packageRoles: list<string>, roleExceptions: array<string, string>} $namingArchitecture */
    $namingArchitecture = require __DIR__.'/naming-architecture.php';
    $fleetRoles = ['Builder', 'Command', 'Contract', 'Data', 'Enum', 'Event', 'Exception', 'Middleware', 'Policy', 'Rule', 'Service'];
    $roles = implode('|', [...$fleetRoles, ...$namingArchitecture['packageRoles']]);
    $unnamed = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', FilesystemIterator::SKIP_DOTS)) as $sourceFile) {
        $name = $sourceFile->getBasename('.php');

        // functions.php holds the testing helpers, not a class.
        if ($name !== 'functions' && preg_match("/(?:{$roles})$/", $name) !== 1) {
            $unnamed[] = $name;
        }
    }

    sort($unnamed);

    // An exact match: a renamed or removed class also drops its exception.
    expect($unnamed)->toBe(array_keys($namingArchitecture['roleExceptions']));
});

arch('src never imports Illuminate Foundation types')
    ->expect('Qiick\HttpBasics')
    ->not->toUse('Illuminate\Foundation');
