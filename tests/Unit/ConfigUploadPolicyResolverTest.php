<?php

declare(strict_types=1);

use Qiick\HttpBasics\Contracts\UploadPolicyResolverContract;
use Qiick\HttpBasics\Errors\ErrorCodeEnum;
use Qiick\HttpBasics\Uploads\ConfigUploadPolicyResolver;
use Qiick\HttpBasics\Uploads\MismatchModeEnum;
use Qiick\HttpBasics\Uploads\UploadRejectedException;

it('resolves the files context with restrictive defaults from config', function (): void {
    /** @var array{uploads: array{contexts: array<string, mixed>, magic_signatures: array<string, mixed>}} $config */
    $config = require dirname(__DIR__, 2).'/config/http-basics.php';

    $resolver = new ConfigUploadPolicyResolver(
        $config['uploads']['contexts'],
        $config['uploads']['magic_signatures'],
    );

    $policy = $resolver->forContext('files');

    expect($policy->maxBytes())->toBe(10 * 1024 * 1024)
        ->and($policy->allowedExtensions())->toContain('pdf', 'png', 'txt')
        ->and($policy->allowedMimeTypes())->toContain('application/pdf', 'image/png', 'text/plain')
        ->and($policy->allowsSvg())->toBeFalse()
        ->and($policy->contentTypeMismatch())->toBe(MismatchModeEnum::Reject)
        ->and($policy->maxUncompressedRatio())->toBe(100)
        ->and($policy->maxUncompressedBytes())->toBe(256 * 1024 * 1024)
        ->and($policy->magicSignatures()['png'] ?? null)->toBe(['89504E470D0A1A0A']);
});

it('throws for an unknown upload context', function (): void {
    $resolver = new ConfigUploadPolicyResolver([]);

    expect(fn () => $resolver->forContext('missing'))
        ->toThrow(InvalidArgumentException::class);
});

it('accepts integer strings for all three upload limits and keeps the default magic', function (): void {
    config(['http-basics.uploads.contexts.chat' => [
        'allowed_extensions' => ['png'],
        'max_bytes' => '100',
        'max_uncompressed_ratio' => '12',
        'max_uncompressed_bytes' => '4096',
        'allows_svg' => true,
        'content_type_mismatch' => 'trust_sniffed',
    ]]);
    bootProvider();

    $policy = app(UploadPolicyResolverContract::class)->forContext('chat');

    expect($policy->allowedExtensions())->toBe(['png'])
        ->and($policy->allowedMimeTypes())->toBeNull()
        ->and($policy->maxBytes())->toBe(100)
        ->and($policy->allowsSvg())->toBeTrue()
        ->and($policy->contentTypeMismatch())->toBe(MismatchModeEnum::TrustSniffed)
        ->and($policy->maxUncompressedRatio())->toBe(12)
        ->and($policy->maxUncompressedBytes())->toBe(4096)
        ->and($policy->magicSignatures()['png'])->toBe(['89504E470D0A1A0A']);
});

it('rejects mistyped upload config at boot and names the key', function (string $key, mixed $value): void {
    config([$key => $value]);

    expect(fn () => bootProvider())->toThrow(InvalidArgumentException::class, $key);
})->with([
    'contexts map' => ['http-basics.uploads.contexts', false],
    'context entry' => ['http-basics.uploads.contexts.files', 'not-a-policy'],
    'invalid maximum' => ['http-basics.uploads.contexts.files.max_bytes', 'unlimited'],
    'overflowing limit' => ['http-basics.uploads.contexts.files.max_bytes', (string) PHP_INT_MAX.'0'],
    'negative maximum' => ['http-basics.uploads.contexts.files.max_bytes', -1],
    'negative maximum string' => ['http-basics.uploads.contexts.files.max_bytes', '-1'],
    'fractional ratio' => ['http-basics.uploads.contexts.files.max_uncompressed_ratio', 5.5],
    'archive maximum' => ['http-basics.uploads.contexts.files.max_uncompressed_bytes', false],
    'extension allowlist' => ['http-basics.uploads.contexts.files.allowed_extensions', ['png' => true]],
    'extension item' => ['http-basics.uploads.contexts.files.allowed_extensions', ['png', 123]],
    'mime allowlist' => ['http-basics.uploads.contexts.files.allowed_mime_types', 'image/png'],
    'boolean archive opt-in' => ['http-basics.uploads.contexts.files.allows_archives', 'false'],
    'boolean svg opt-in' => ['http-basics.uploads.contexts.files.allows_svg', 1],
    'unsupported mismatch value' => ['http-basics.uploads.contexts.files.content_type_mismatch', 'nope'],
    'invalid mismatch type' => ['http-basics.uploads.contexts.files.content_type_mismatch', 123],
    'magic signatures map' => ['http-basics.uploads.magic_signatures', 'AABB'],
    'unkeyed magic signatures' => ['http-basics.uploads.magic_signatures', [['AABB']]],
    'malformed magic signatures' => ['http-basics.uploads.magic_signatures.png', 'AABB'],
]);

it('keeps explicit nullable allowlists, integer limits and magic overrides', function (): void {
    $resolver = new ConfigUploadPolicyResolver([
        'files' => [
            'allowed_extensions' => null,
            'allowed_mime_types' => ['image/png'],
            'max_bytes' => 0,
            'max_uncompressed_bytes' => 4096,
            'allows_archives' => true,
            'magic_signatures' => ['png' => ['AABB']],
        ],
        'bare' => [],
    ]);

    $policy = $resolver->forContext('files');
    $barePolicy = $resolver->forContext('bare');

    expect($policy->allowedExtensions())->toBeNull()
        ->and($policy->allowedMimeTypes())->toBe(['image/png'])
        ->and($policy->contentTypeMismatch())->toBe(MismatchModeEnum::Reject)
        ->and($policy->maxBytes())->toBe(0)
        ->and($policy->maxUncompressedBytes())->toBe(4096)
        ->and($policy->allowsArchives())->toBeTrue()
        ->and($policy->magicSignatures())->toBe(['png' => ['AABB']])
        ->and($barePolicy->allowsSvg())->toBeFalse()
        ->and($barePolicy->allowsArchives())->toBeFalse()
        ->and($barePolicy->maxUncompressedBytes())->toBeNull()
        ->and($barePolicy->magicSignatures())->toBe([]);
});

it('refuses blank names in upload contexts, lists and signatures', function (array $contexts, array $magic, string $message): void {
    expect(fn () => new ConfigUploadPolicyResolver($contexts, $magic))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'context without a name' => [['' => []], [], 'http-basics.uploads.contexts must map context names to policy arrays.'],
    'blank extension' => [['files' => ['allowed_extensions' => ['png', '  ']]], [], 'http-basics.uploads.contexts.files.allowed_extensions must be a list of strings.'],
    'signature without an extension' => [[], ['' => ['8950']], 'http-basics.uploads.magic_signatures must map extensions to lists of signatures.'],
]);

it('rejects an upload with 422 unless the caller names another status', function (): void {
    expect((new UploadRejectedException(ErrorCodeEnum::UploadForbiddenType, 'Blocked.'))->getStatusCode())->toBe(422)
        ->and((new UploadRejectedException(ErrorCodeEnum::UploadForbiddenType, 'Too large.', 413))->getStatusCode())->toBe(413);
});
