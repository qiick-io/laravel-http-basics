<?php

declare(strict_types=1);

namespace Qiick\HttpBasics;

/*
 * The 1.0 naming pass renamed public classes, interfaces and enums that beta products
 * already import, implement and type-hint. Each previous name stays a deprecated alias
 * of its current class until 2.0, so a beta product keeps working before it updates its
 * imports. The alias is created lazily, the first time the previous name is used, so a
 * product that never uses one loads nothing extra. HttpBasicsServiceProvider also maps
 * the previous names in the container, so a binding made under one still wins.
 */

/**
 * A function rather than a constant, so the map is built while tests run and
 * mutation testing can see which test covers it.
 *
 * @return array<class-string, class-string> previous name => current name
 */
function previousClassNames(): array
{
    return [
        'Qiick\HttpBasics\Contracts\CredentialBucketResolver' => Contracts\CredentialBucketResolverContract::class,
        'Qiick\HttpBasics\Contracts\DefaultLocaleResolver' => Contracts\DefaultLocaleResolverContract::class,
        'Qiick\HttpBasics\Contracts\ErrorRenderer' => Contracts\ErrorRendererContract::class,
        'Qiick\HttpBasics\Contracts\IdGenerator' => Contracts\IdGeneratorContract::class,
        'Qiick\HttpBasics\Contracts\IdempotencyStore' => Contracts\IdempotencyStoreContract::class,
        'Qiick\HttpBasics\Contracts\SupportedLocales' => Contracts\SupportedLocalesContract::class,
        'Qiick\HttpBasics\Contracts\TrustedProxyDetector' => Contracts\TrustedProxyDetectorContract::class,
        'Qiick\HttpBasics\Cors\AllowedOriginsResolver' => Cors\AllowedOriginsResolverContract::class,
        'Qiick\HttpBasics\Errors\ErrorCode' => Errors\ErrorCodeEnum::class,
        'Qiick\HttpBasics\Errors\ErrorCodeAugmentor' => Errors\ErrorCodeAugmenter::class,
        'Qiick\HttpBasics\Errors\ErrorCodeResolver' => Errors\ErrorCodeResolverContract::class,
        'Qiick\HttpBasics\Errors\ExceptionRespondBinder' => Errors\ExceptionRespondBinderContract::class,
        'Qiick\HttpBasics\Errors\MachineDoorJson' => Errors\ApiRouteJson::class,
        'Qiick\HttpBasics\Errors\ProblemInstanceResolver' => Errors\ProblemInstanceResolverContract::class,
        'Qiick\HttpBasics\Idempotency\ClaimOutcome' => Idempotency\ClaimOutcomeEnum::class,
        'Qiick\HttpBasics\Idempotency\FleetErrorRenderer' => Idempotency\JsonErrorRenderer::class,
        'Qiick\HttpBasics\Idempotency\IdempotencyKeyFormat' => Idempotency\IdempotencyKeyFormatEnum::class,
        'Qiick\HttpBasics\Locale\LocaleSource' => Locale\LocaleSourceEnum::class,
        'Qiick\HttpBasics\Locale\MachineDoorClassifier' => Locale\ApiRouteClassifier::class,
        'Qiick\HttpBasics\RequestId\RequestIdAcceptFrom' => RequestId\RequestIdAcceptFromEnum::class,
        'Qiick\HttpBasics\RequestId\RequestIdSource' => RequestId\RequestIdSourceEnum::class,
        'Qiick\HttpBasics\Security\CspMode' => Security\CspModeEnum::class,
        'Qiick\HttpBasics\Security\CspNonceProvider' => Security\CspNonceProviderContract::class,
        'Qiick\HttpBasics\Security\CspPolicyBuilder' => Security\CspPolicyBuilderContract::class,
        'Qiick\HttpBasics\Uploads\MalwareScanner' => Uploads\MalwareScannerContract::class,
        'Qiick\HttpBasics\Uploads\MismatchMode' => Uploads\MismatchModeEnum::class,
        'Qiick\HttpBasics\Uploads\ScanResult' => Uploads\ScanResultEnum::class,
        'Qiick\HttpBasics\Uploads\UploadPolicy' => Uploads\UploadPolicyContract::class,
        'Qiick\HttpBasics\Uploads\UploadPolicyResolver' => Uploads\UploadPolicyResolverContract::class,
    ];
}

// Registered on its own, so it also answers under composer's --classmap-authoritative.
spl_autoload_register(static function (string $className): void {
    $currentName = previousClassNames()[$className] ?? null;

    if ($currentName !== null) {
        class_alias($currentName, $className);
    }
});
