<?php

declare(strict_types=1);

/*
 * The beta naming aliases were removed before 1.0. A product must use the
 * current class, interface and enum names: previous names no longer resolve,
 * are not container aliases, and only a binding under a current contract name
 * is used by the package.
 */

use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\IdempotencyStoreContract;
use Qiick\HttpBasics\Errors\ProblemDetailsErrorRenderer;
use Qiick\HttpBasics\Errors\ProblemInstanceResolverContract;
use Qiick\HttpBasics\Idempotency\IdempotencyRejection;
use Qiick\HttpBasics\Locale\ApiRouteClassifier;
use Qiick\HttpBasics\Uploads\MalwareScannerContract;
use Qiick\HttpBasics\Uploads\ScanResultEnum;
use Qiick\HttpBasics\Uploads\UploadValidator;

/** A product scanner written against the current names. */
function currentNameScanner(): MalwareScannerContract
{
    return new class implements MalwareScannerContract
    {
        public function scanPath(string $absolutePath): ScanResultEnum
        {
            return ScanResultEnum::Clean;
        }

        public function scanBytes(string $bytes): ScanResultEnum
        {
            return ScanResultEnum::Clean;
        }
    };
}

// Every public name 1.0.0-beta.2 shipped that the naming pass changed.
dataset('removed class names', [
    'CredentialBucketResolver' => 'Qiick\HttpBasics\Contracts\CredentialBucketResolver',
    'DefaultLocaleResolver' => 'Qiick\HttpBasics\Contracts\DefaultLocaleResolver',
    'ErrorRenderer' => 'Qiick\HttpBasics\Contracts\ErrorRenderer',
    'IdGenerator' => 'Qiick\HttpBasics\Contracts\IdGenerator',
    'IdempotencyStore' => 'Qiick\HttpBasics\Contracts\IdempotencyStore',
    'SupportedLocales' => 'Qiick\HttpBasics\Contracts\SupportedLocales',
    'TrustedProxyDetector' => 'Qiick\HttpBasics\Contracts\TrustedProxyDetector',
    'AllowedOriginsResolver' => 'Qiick\HttpBasics\Cors\AllowedOriginsResolver',
    'ErrorCode' => 'Qiick\HttpBasics\Errors\ErrorCode',
    'ErrorCodeAugmentor' => 'Qiick\HttpBasics\Errors\ErrorCodeAugmentor',
    'ErrorCodeResolver' => 'Qiick\HttpBasics\Errors\ErrorCodeResolver',
    'ExceptionRespondBinder' => 'Qiick\HttpBasics\Errors\ExceptionRespondBinder',
    'MachineDoorJson' => 'Qiick\HttpBasics\Errors\MachineDoorJson',
    'ProblemInstanceResolver' => 'Qiick\HttpBasics\Errors\ProblemInstanceResolver',
    'ClaimOutcome' => 'Qiick\HttpBasics\Idempotency\ClaimOutcome',
    'FleetErrorRenderer' => 'Qiick\HttpBasics\Idempotency\FleetErrorRenderer',
    'IdempotencyKeyFormat' => 'Qiick\HttpBasics\Idempotency\IdempotencyKeyFormat',
    'LocaleSource' => 'Qiick\HttpBasics\Locale\LocaleSource',
    'MachineDoorClassifier' => 'Qiick\HttpBasics\Locale\MachineDoorClassifier',
    'RequestIdAcceptFrom' => 'Qiick\HttpBasics\RequestId\RequestIdAcceptFrom',
    'RequestIdSource' => 'Qiick\HttpBasics\RequestId\RequestIdSource',
    'CspMode' => 'Qiick\HttpBasics\Security\CspMode',
    'CspNonceProvider' => 'Qiick\HttpBasics\Security\CspNonceProvider',
    'CspPolicyBuilder' => 'Qiick\HttpBasics\Security\CspPolicyBuilder',
    'MalwareScanner' => 'Qiick\HttpBasics\Uploads\MalwareScanner',
    'MismatchMode' => 'Qiick\HttpBasics\Uploads\MismatchMode',
    'ScanResult' => 'Qiick\HttpBasics\Uploads\ScanResult',
    'UploadPolicy' => 'Qiick\HttpBasics\Uploads\UploadPolicy',
    'UploadPolicyResolver' => 'Qiick\HttpBasics\Uploads\UploadPolicyResolver',
]);

it('does not resolve a removed class name', function (string $removedName): void {
    expect(class_exists($removedName) || interface_exists($removedName) || enum_exists($removedName))->toBeFalse();
})->with('removed class names');

it('does not expose the removed classifier and rejection methods', function (): void {
    expect(method_exists(ApiRouteClassifier::class, 'isMachineDoor'))->toBeFalse()
        ->and(method_exists(IdempotencyRejection::class, 'idempotencyErrorCode'))->toBeFalse()
        ->and(app(ApiRouteClassifier::class)->isApiRoute(Request::create('/api/users')))->toBeTrue();
});

it('does not alias a removed name in the container', function (): void {
    expect(app()->isAlias('Qiick\HttpBasics\Uploads\MalwareScanner'))->toBeFalse()
        ->and(app()->isAlias('Qiick\HttpBasics\Contracts\IdempotencyStore'))->toBeFalse()
        ->and(app(MalwareScannerContract::class))->toBe(app(MalwareScannerContract::class))
        ->and(app(IdempotencyStoreContract::class))->toBe(app(IdempotencyStoreContract::class));
});

it('uses a product scanner bound under the current interface name', function (): void {
    $scanner = currentNameScanner();
    app()->instance(MalwareScannerContract::class, $scanner);
    app()->forgetInstance(UploadValidator::class);

    expect(app(MalwareScannerContract::class))->toBe($scanner)
        ->and(wiredProperty(app(UploadValidator::class), 'scanner'))->toBe($scanner);
});

it('uses a problem instance resolver bound under the current name', function (): void {
    config(['http-basics.errors.format' => 'problem_details']);
    $instances = new class implements ProblemInstanceResolverContract
    {
        public function instance(Request $request, string $errorCode): ?string
        {
            return null;
        }
    };
    app()->instance(ProblemInstanceResolverContract::class, $instances);
    app()->forgetInstance(ProblemDetailsErrorRenderer::class);

    expect(wiredProperty(app(ProblemDetailsErrorRenderer::class), 'instances'))->toBe($instances);
});
