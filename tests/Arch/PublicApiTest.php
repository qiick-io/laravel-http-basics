<?php

declare(strict_types=1);

use Illuminate\Contracts\Validation\ValidationRule;
use Qiick\HttpBasics\Http\VaryHeaderMerger;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;

/*
 * docs/public-api.md is the frozen 1.0 surface: every class, interface and enum in
 * src/ says whether it belongs to it (@api) or not (@internal), and the page lists
 * every @api one.
 */

/**
 * @return array<string, string> class short name => the docblock right above it
 */
function sourceClassDocblocks(): array
{
    $docblocks = [];
    $sourceFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__, 2).'/src', FilesystemIterator::SKIP_DOTS));

    foreach ($sourceFiles as $sourceFile) {
        $source = (string) file_get_contents((string) $sourceFile);

        if (preg_match('/(\/\*\*(?:(?!\*\/).)*\*\/)\s*\n(?:final |abstract )?(?:readonly )?(?:class|interface|enum|trait) (\w+)/s', $source, $match) === 1) {
            $docblocks[$match[2]] = $match[1];
        }
    }

    ksort($docblocks);

    return $docblocks;
}

it('marks every class in src as @api or @internal, never both', function (): void {
    foreach (sourceClassDocblocks() as $class => $docblock) {
        $isApi = str_contains($docblock, '@api');
        $isInternal = str_contains($docblock, '@internal');

        expect($isApi xor $isInternal)->toBeTrue("{$class} must be marked either @api or @internal.");
    }
});

it('lists every @api class in docs/public-api.md, and nothing else', function (): void {
    $page = (string) file_get_contents(dirname(__DIR__, 2).'/docs/public-api.md');
    preg_match_all('/^- `(\w+)` \((?:class|interface|enum)\)$/m', $page, $listed);

    $apiClasses = array_keys(array_filter(sourceClassDocblocks(), static fn (string $docblock): bool => str_contains($docblock, '@api')));
    $listedClasses = $listed[1];
    sort($listedClasses);

    expect($listedClasses)->toBe($apiClasses);
});

it('preserves the VaryHeaderMerger public method signature', function (): void {
    $method = new ReflectionMethod(VaryHeaderMerger::class, 'add');
    $parameters = array_map(
        static fn (ReflectionParameter $parameter): string => $parameter->getType().' $'.$parameter->getName(),
        $method->getParameters(),
    );

    expect($method->isPublic())->toBeTrue()
        ->and($method->isStatic())->toBeTrue()
        ->and($method->getNumberOfRequiredParameters())->toBe(2)
        ->and($parameters)->toBe([ResponseHeaderBag::class.' $headers', 'string $token'])
        ->and((string) $method->getReturnType())->toBe('void');
});

it('keeps API interfaces, response data, exceptions and rules in their named roles', function (): void {
    $root = dirname(__DIR__, 2).'/src';
    $sourceFiles = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

    foreach ($sourceFiles as $sourceFile) {
        if ($sourceFile->getExtension() !== 'php' || $sourceFile->getFilename() === 'functions.php') {
            continue;
        }

        $name = $sourceFile->getBasename('.php');
        $namespacePath = substr($sourceFile->getPath(), strlen($root));
        $class = 'Qiick\\HttpBasics'.str_replace(DIRECTORY_SEPARATOR, '\\', $namespacePath).'\\'.$name;
        $reflection = new ReflectionClass($class);

        if ($reflection->isInterface()) {
            expect($reflection->getNamespaceName())->toBe('Qiick\\HttpBasics\\Contracts')
                ->and($name)->toEndWith('Contract');
        } elseif ($reflection->isSubclassOf(Exception::class)) {
            expect($name)->toEndWith('Exception');
        } elseif ($reflection->implementsInterface(ValidationRule::class)) {
            expect($name)->toEndWith('Rule');
        } elseif ($reflection->isReadOnly() && ! in_array($name, ['ApiRouteClassifier', 'ErasureReport', 'SubjectErasedEvent'], true)) {
            // The fleet erasure suite requires ErasureReport. Classifiers and events have their own roles.
            expect($name)->toEndWith('Data');
        }
    }
});

/**
 * PackageArchitectureTest keeps every class without a role suffix in `roleExceptions`. The public
 * ones freeze with docs/public-api.md, so the "Naming exceptions" table lists exactly those.
 */
it('documents exactly the public classes that keep a name without a role suffix', function (): void {
    /** @var array{roleExceptions: array<string, string>} $namingArchitecture */
    $namingArchitecture = require __DIR__.'/naming-architecture.php';
    $docblocks = sourceClassDocblocks();
    $publicExceptions = array_keys(array_filter(
        $namingArchitecture['roleExceptions'],
        static fn (string $reason, string $class): bool => str_contains($docblocks[$class] ?? '', '@api'),
        ARRAY_FILTER_USE_BOTH,
    ));

    preg_match('/^### Naming exceptions\R(.*?)(?=^#{1,3} |\z)/ms', (string) file_get_contents(__DIR__.'/../../docs/public-api.md'), $section);
    preg_match_all('/^\| ([^|\r\n]+) \|/m', $section[1] ?? '', $firstCells);
    preg_match_all('/`([A-Z][A-Za-z]+)`/', implode("\n", $firstCells[1]), $documented);
    sort($publicExceptions);
    $documentedClasses = $documented[1];
    sort($documentedClasses);

    // Both ways: an unlisted public exception fails, and so does a documented class that is gone.
    expect($documentedClasses)->toBe($publicExceptions);
});
