<?php

declare(strict_types=1);

/**
 * This repo's settings for the shared `NamingArchitectureTest.php` (qiick standards).
 *
 * Written once by the sync, never overwritten or checked: it is this repo's own.
 * Package-only rules (Laravel namespace, no Foundation in src/, @api surface) are
 * in `PackageArchitectureTest.php`.
 */
return [
    'namespace' => 'Qiick\HttpBasics',

    // Every contract and enum carries its suffix since the 1.0 naming pass.
    'ignoring' => [],

    'suffixes' => [
        'Laravel' => 'ServiceProvider',
        'Console' => 'Command',
    ],

    'controllerPublicMethods' => [],
];
