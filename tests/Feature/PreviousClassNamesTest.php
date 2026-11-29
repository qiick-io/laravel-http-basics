<?php

declare(strict_types=1);

/*
 * A beta product written against the names before the 1.0 naming pass keeps working:
 * every previous name is an alias of its current class, a product class can still
 * implement and type-hint it, and a container binding made under it is still used.
 */

use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;
use Qiick\HttpBasics\Errors\ProblemDetailsErrorRenderer;
use Qiick\HttpBasics\Errors\ProblemInstanceResolver;
use Qiick\HttpBasics\Locale\ApiRouteClassifier;
use Qiick\HttpBasics\Locale\MachineDoorClassifier;
use Qiick\HttpBasics\Uploads\MalwareScanner;
use Qiick\HttpBasics\Uploads\MalwareScannerContract;
use Qiick\HttpBasics\Uploads\ScanResult;
use Qiick\HttpBasics\Uploads\ScanResultEnum;
use Qiick\HttpBasics\Uploads\UploadValidator;

/** A product scanner written against the previous names. */
function previousNameScanner(): MalwareScanner
{
    return new class implements MalwareScanner
    {
        public function scanPath(string $absolutePath): ScanResult
        {
            return ScanResult::Clean;
        }

        public function scanBytes(string $bytes): ScanResult
        {
            return ScanResult::Clean;
        }
    };
}

// Every public name 1.0.0-beta.2 shipped that the naming pass changed.
dataset('previous class names', [
    'CredentialBucketResolver' => ['Qiick\HttpBasics\Contracts\CredentialBucketResolver', 'Qiick\HttpBasics\Contracts\CredentialBucketResolverContract'],
    'DefaultLocaleResolver' => ['Qiick\HttpBasics\Contracts\DefaultLocaleResolver', 'Qiick\HttpBasics\Contracts\DefaultLocaleResolverContract'],
    'ErrorRenderer' => ['Qiick\HttpBasics\Contracts\ErrorRenderer', 'Qiick\HttpBasics\Contracts\ErrorRendererContract'],
    'IdGenerator' => ['Qiick\HttpBasics\Contracts\IdGenerator', 'Qiick\HttpBasics\Contracts\IdGeneratorContract'],
    'IdempotencyStore' => ['Qiick\HttpBasics\Contracts\IdempotencyStore', 'Qiick\HttpBasics\Contracts\IdempotencyStoreContract'],
    'SupportedLocales' => ['Qiick\HttpBasics\Contracts\SupportedLocales', 'Qiick\HttpBasics\Contracts\SupportedLocalesContract'],
    'TrustedProxyDetector' => ['Qiick\HttpBasics\Contracts\TrustedProxyDetector', 'Qiick\HttpBasics\Contracts\TrustedProxyDetectorContract'],
    'AllowedOriginsResolver' => ['Qiick\HttpBasics\Cors\AllowedOriginsResolver', 'Qiick\HttpBasics\Cors\AllowedOriginsResolverContract'],
    'ErrorCode' => ['Qiick\HttpBasics\Errors\ErrorCode', 'Qiick\HttpBasics\Errors\ErrorCodeEnum'],
    'ErrorCodeAugmentor' => ['Qiick\HttpBasics\Errors\ErrorCodeAugmentor', 'Qiick\HttpBasics\Errors\ErrorCodeAugmenter'],
    'ErrorCodeResolver' => ['Qiick\HttpBasics\Errors\ErrorCodeResolver', 'Qiick\HttpBasics\Errors\ErrorCodeResolverContract'],
    'ExceptionRespondBinder' => ['Qiick\HttpBasics\Errors\ExceptionRespondBinder', 'Qiick\HttpBasics\Errors\ExceptionRespondBinderContract'],
    'MachineDoorJson' => ['Qiick\HttpBasics\Errors\MachineDoorJson', 'Qiick\HttpBasics\Errors\ApiRouteJson'],
    'ProblemInstanceResolver' => ['Qiick\HttpBasics\Errors\ProblemInstanceResolver', 'Qiick\HttpBasics\Errors\ProblemInstanceResolverContract'],
    'ClaimOutcome' => ['Qiick\HttpBasics\Idempotency\ClaimOutcome', 'Qiick\HttpBasics\Idempotency\ClaimOutcomeEnum'],
    'FleetErrorRenderer' => ['Qiick\HttpBasics\Idempotency\FleetErrorRenderer', 'Qiick\HttpBasics\Idempotency\JsonErrorRenderer'],
    'IdempotencyKeyFormat' => ['Qiick\HttpBasics\Idempotency\IdempotencyKeyFormat', 'Qiick\HttpBasics\Idempotency\IdempotencyKeyFormatEnum'],
    'LocaleSource' => ['Qiick\HttpBasics\Locale\LocaleSource', 'Qiick\HttpBasics\Locale\LocaleSourceEnum'],
    'MachineDoorClassifier' => ['Qiick\HttpBasics\Locale\MachineDoorClassifier', 'Qiick\HttpBasics\Locale\ApiRouteClassifier'],
    'RequestIdAcceptFrom' => ['Qiick\HttpBasics\RequestId\RequestIdAcceptFrom', 'Qiick\HttpBasics\RequestId\RequestIdAcceptFromEnum'],
    'RequestIdSource' => ['Qiick\HttpBasics\RequestId\RequestIdSource', 'Qiick\HttpBasics\RequestId\RequestIdSourceEnum'],
    'CspMode' => ['Qiick\HttpBasics\Security\CspMode', 'Qiick\HttpBasics\Security\CspModeEnum'],
    'CspNonceProvider' => ['Qiick\HttpBasics\Security\CspNonceProvider', 'Qiick\HttpBasics\Security\CspNonceProviderContract'],
    'CspPolicyBuilder' => ['Qiick\HttpBasics\Security\CspPolicyBuilder', 'Qiick\HttpBasics\Security\CspPolicyBuilderContract'],
    'MalwareScanner' => ['Qiick\HttpBasics\Uploads\MalwareScanner', 'Qiick\HttpBasics\Uploads\MalwareScannerContract'],
    'MismatchMode' => ['Qiick\HttpBasics\Uploads\MismatchMode', 'Qiick\HttpBasics\Uploads\MismatchModeEnum'],
    'ScanResult' => ['Qiick\HttpBasics\Uploads\ScanResult', 'Qiick\HttpBasics\Uploads\ScanResultEnum'],
    'UploadPolicy' => ['Qiick\HttpBasics\Uploads\UploadPolicy', 'Qiick\HttpBasics\Uploads\UploadPolicyContract'],
    'UploadPolicyResolver' => ['Qiick\HttpBasics\Uploads\UploadPolicyResolver', 'Qiick\HttpBasics\Uploads\UploadPolicyResolverContract'],
]);

it('resolves every previous name to its current class', function (string $previousName, string $currentName): void {
    expect((new ReflectionClass($previousName))->getName())->toBe($currentName);
})->with('previous class names');

it('lets a product class implement and type-hint a previous name', function (): void {
    $scanner = previousNameScanner();

    expect($scanner)->toBeInstanceOf(MalwareScannerContract::class)
        ->and($scanner->scanBytes(''))->toBe(ScanResultEnum::Clean);
});

it('uses a product scanner bound under the previous interface name', function (): void {
    $scanner = previousNameScanner();
    app()->singleton(MalwareScanner::class, static fn () => $scanner);
    app()->forgetInstance(UploadValidator::class);

    expect(app(MalwareScannerContract::class))->toBe($scanner)
        ->and(wiredProperty(app(UploadValidator::class), 'scanner'))->toBe($scanner);
});

it('prefers a binding under the current name over the previous one', function (): void {
    $previousScanner = previousNameScanner();
    $currentScanner = previousNameScanner();
    app()->instance(MalwareScanner::class, $previousScanner);
    app()->instance(MalwareScannerContract::class, $currentScanner);

    expect(app(MalwareScannerContract::class))->toBe($currentScanner);
});

it('resolves a previous name from the container to the current binding', function (): void {
    expect(app(MalwareScanner::class))->toBe(app(MalwareScannerContract::class))
        ->and(app('Qiick\HttpBasics\Contracts\IdempotencyStore'))->toBe(app(IdempotencyStoreContract::class))
        ->and(app(MachineDoorClassifier::class))->toBe(app(ApiRouteClassifier::class))
        ->and(app(MachineDoorClassifier::class)->isMachineDoor(Request::create('/api/users')))->toBeTrue();
});

it('uses a problem instance resolver bound under the previous name', function (): void {
    config(['http-basics.errors.format' => 'problem_details']);
    $instances = new class implements ProblemInstanceResolver
    {
        public function instance(Request $request, string $errorCode): ?string
        {
            return null;
        }
    };
    app()->instance(ProblemInstanceResolver::class, $instances);

    expect(wiredProperty(app(ProblemDetailsErrorRenderer::class), 'instances'))->toBe($instances);
});
