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

    // This package groups classes by feature (Cors, Idempotency, Uploads, …), so the
    // per-directory suffixes above reach few of them. PackageArchitectureTest.php
    // checks every class in src/ against the fleet roles plus these package roles.
    'packageRoles' => [
        'Augmenter', 'Catalog', 'Classifier', 'Detector', 'Eraser', 'Exporter', 'Generator',
        'Marker', 'Merger', 'Negotiator', 'Normalizer', 'Propagator', 'Provider', 'Renderer',
        'Resolver', 'Sanitizer', 'Scanner', 'ServiceProvider', 'Store', 'Validator', 'Verifier',
    ],

    // Names kept without a role suffix. The public ones freeze at 1.0 and are listed
    // with the same reasons in docs/public-api.md ("Naming exceptions").
    'roleExceptions' => [
        'ApiRouteJson' => 'Static factory for the shouldRenderJsonWhen() callback. It already replaced the beta name MachineDoorJson, and the README setup snippet uses it.',
        'ArraySupportedLocales' => 'Named after SupportedLocalesContract, which it implements.',
        'ConfigSupportedLocales' => 'Named after SupportedLocalesContract, which it implements.',
        'DetectedMimeExtension' => 'Lookup table named after the value it returns.',
        'ErasureReport' => 'The fleet erasure contract fixes this name.',
        'Fingerprinter' => 'The name is its role: it fingerprints a request.',
        'HardFloor' => 'Domain term for the extensions no upload policy can allow.',
        'IdempotencyRecord' => 'Eloquent model: a bare domain noun.',
        'PackageConfig' => 'Internal typed reader of the package config.',
        'VaryHeader' => 'Named after the HTTP header it updates.',
    ],
];
