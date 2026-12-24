<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Qiick\HttpBasics\Idempotency\Fingerprinter;
use Qiick\HttpBasics\Idempotency\PayloadTooLargeException;

it('canonicalizes json whitespace key order and zero fractions', function (): void {
    $fingerprinter = new Fingerprinter;

    $first = Request::create(
        '/items',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        '{"b":2,"a":{"z":0,"y":1.0}}',
    );

    $second = Request::create(
        '/items',
        'POST',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        "{\n  \"a\": {\"y\": 1.0, \"z\": 0},\n  \"b\": 2\n}",
    );

    expect($fingerprinter->fingerprint($first, 1048576))->toBe($fingerprinter->fingerprint($second, 1048576));
});

it('preserves duplicate query values in encounter order', function (): void {
    $fingerprinter = new Fingerprinter;

    $first = Request::create(
        '/items?tag=a&tag=b',
        'POST',
        ['tag' => ['a', 'b']],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        '{}',
    );

    $second = Request::create(
        '/items?tag=b&tag=a',
        'POST',
        ['tag' => ['b', 'a']],
        [],
        [],
        ['CONTENT_TYPE' => 'application/json'],
        '{}',
    );

    expect($fingerprinter->fingerprint($first, 1048576))->not->toBe($fingerprinter->fingerprint($second, 1048576));
});

it('treats paths with and without trailing segments as distinct', function (): void {
    $fingerprinter = new Fingerprinter;

    $withSlash = Request::create('/items/', 'POST', [], [], [], [], '{}');
    $without = Request::create('/items', 'POST', [], [], [], [], '{}');

    expect($fingerprinter->fingerprint($withSlash, 1048576))
        ->not->toBe($fingerprinter->fingerprint($without, 1048576));
});

it('includes accept language suffix when provided', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/api/widgets', 'POST', [], [], [], [], '{}');

    $without = $fingerprinter->fingerprint($request, 1048576);
    $withGerman = $fingerprinter->fingerprint($request, 1048576, 'de-DE,de;q=0.9,en;q=0.8');

    expect($withGerman)->not->toBe($without)
        ->and($withGerman)->toBe('v2:sha256:'.hash('sha256', "POST\n/api/widgets\napplication/x-www-form-urlencoded\n\n{}\nde-DE,de;q=0.9,en;q=0.8"))
        ->and($without)->toBe('v2:sha256:'.hash('sha256', "POST\n/api/widgets\napplication/x-www-form-urlencoded\n\n{}\n"));
});

it('rejects oversize bodies', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/items', 'POST', [], [], [], [], str_repeat('a', 20));

    $fingerprinter->fingerprint($request, 10);
})->throws(PayloadTooLargeException::class);

it('uppercases the method and joins path with a sorted query marker', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/items?b=2&a=1', 'post', [], [], [], [], '{}');

    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items?a=1&b=2\napplication/x-www-form-urlencoded\n\n{}\n"));
});

it('omits the query marker when the query string is empty', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/items', 'POST', [], [], [], [], '{}');

    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items\napplication/x-www-form-urlencoded\n\n{}\n"));
});

it('rejects bodies that equal the max byte limit only when over', function (): void {
    $fingerprinter = new Fingerprinter;
    $body = '{"a":1}';
    $request = Request::create('/items', 'POST', [], [], [], [], $body);

    expect($fingerprinter->fingerprint($request, strlen($body)))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items\napplication/x-www-form-urlencoded\n\n{\"a\":1}\n"));
});

it('encodes scalar and non-scalar query values', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/items', 'POST', [], [], [], [], '{}');
    $queryParameters = new ReflectionProperty($request->query, 'parameters');
    $queryParameters->setValue($request->query, [
        'plain' => 'x y',
        'list' => ['a', new stdClass],
        'object' => new stdClass,
    ]);

    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items?list=a&list=&object=&plain=x%20y\napplication/x-www-form-urlencoded\n\n{}\n"));
});

it('returns an empty canonical body for empty content', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/items', 'POST', [], [], [], [], '');

    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items\napplication/x-www-form-urlencoded\n\n\n"));
});

it('sorts nested objects and preserves list order', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create(
        '/items',
        'POST',
        [],
        [],
        [],
        [],
        '{"z":[{"b":1,"a":2},{"c":3}],"a":true}',
    );

    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items\napplication/x-www-form-urlencoded\n\n{\"a\":true,\"z\":[{\"a\":2,\"b\":1},{\"c\":3}]}\n"));
});

it('ignores the order of keys that PHP compares as numbers', function (string $firstKey, string $secondKey): void {
    $fingerprint = static fn (string $query, string $body): string => (new Fingerprinter)->fingerprint(
        Request::create('/items?'.$query, 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: $body),
        1024,
    );

    expect($fingerprint('', "{\"{$firstKey}\":1,\"{$secondKey}\":2}"))
        ->toBe($fingerprint('', "{\"{$secondKey}\":2,\"{$firstKey}\":1}"))
        ->and($fingerprint("{$firstKey}=1&{$secondKey}=2", '{}'))
        ->toBe($fingerprint("{$secondKey}=2&{$firstKey}=1", '{}'));
})->with([
    'exponent' => ['10', '1e1'],
    'fraction' => ['1', '1.0'],
    'leading zero' => ['7', '07'],
]);

it('preserves zero fractions in encoded json', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/items', 'POST', [], [], [], [], '{"n":1.0}');

    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items\napplication/x-www-form-urlencoded\n\n{\"n\":1.0}\n"));
});

it('uppercases methods that the request object leaves lowercase', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = new class extends Request
    {
        public function getMethod(): string
        {
            return 'post';
        }
    };
    $request->initialize(request: [], attributes: [], cookies: [], files: [], server: [
        'REQUEST_URI' => '/items',
        'REQUEST_METHOD' => 'POST',
    ], content: '{}');
    $request->server->set('REQUEST_URI', '/items');

    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items\n\n\n{}\n"));
});

it('stringifies integer query values in the canonical query', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/items', 'POST', [], [], [], [], '{}');
    $queryParameters = new ReflectionProperty($request->query, 'parameters');
    $queryParameters->setValue($request->query, [
        'n' => 2,
        'tags' => [1, 2],
    ]);

    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items?n=2&tags=1&tags=2\napplication/x-www-form-urlencoded\n\n{}\n"));
});

it('keeps unicode and slashes unescaped in the canonical json body', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/items', 'POST', [], [], [], [], '{"p":"a/b","t":"café"}');

    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items\napplication/x-www-form-urlencoded\n\n{\"p\":\"a/b\",\"t\":\"café\"}\n"));
});

it('accepts json at depth 511 which fails if the decode limit is decremented', function (): void {
    $fingerprinter = new Fingerprinter;
    $nested = '';

    for ($depth = 0; $depth < 511; $depth++) {
        $nested .= '{"a":';
    }
    $nested .= '1';

    for ($depth = 0; $depth < 511; $depth++) {
        $nested .= '}';
    }
    $request = Request::create('/items', 'POST', [], [], [], [], $nested);

    expect($fingerprinter->fingerprint($request, 1048576))->toBeString()->not->toBe('');
});

it('includes the credential bucket in the fingerprint material', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/api/widgets', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{}');

    expect($fingerprinter->fingerprint($request, 1048576, '', 'tenant:a'))
        ->not->toBe($fingerprinter->fingerprint($request, 1048576, '', 'tenant:b'))
        ->and($fingerprinter->fingerprint($request, 1048576, '', 'tenant:a'))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/api/widgets\napplication/json\ntenant:a\n{}\n"));
});

it('canonicalizes nested query bags when QUERY_STRING is absent', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/items', 'POST', [], [], [], [], '{}');
    $request->server->remove('QUERY_STRING');
    $queryParameters = new ReflectionProperty($request->query, 'parameters');
    $queryParameters->setValue($request->query, [
        'a' => ['b' => '1', 'c' => ['d' => '2']],
        'list' => ['x', ['y' => 'z']],
        'empty' => [],
    ]);

    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items?a%5Bb%5D=1&a%5Bc%5D%5Bd%5D=2&empty=&list=x&list%5By%5D=z\napplication/x-www-form-urlencoded\n\n{}\n"));
});

it('indexes the items of a nested list and ignores empty list items at the same version', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/items', 'POST', [], [], [], [], '{}');
    $request->server->remove('QUERY_STRING');
    $queryParameters = new ReflectionProperty($request->query, 'parameters');
    $queryParameters->setValue($request->query, [
        'matrix' => [['a', 'b'], ['c']],
        'list' => ['x', ['y' => 'z'], []],
    ]);

    // Version 2 records index a nested list's items under its parent (matrix[0]) and add no pair for [].
    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items?list=x&list%5By%5D=z&matrix%5B0%5D=a&matrix%5B0%5D=c&matrix%5B1%5D=b\napplication/x-www-form-urlencoded\n\n{}\n"))
        ->not->toBe('v2:sha256:'.hash('sha256', "POST\n/items?list=x&list%5By%5D=z&matrix=a&matrix=b&matrix=c\napplication/x-www-form-urlencoded\n\n{}\n"))
        ->not->toBe('v2:sha256:'.hash('sha256', "POST\n/items?list=&list=x&list%5By%5D=z&matrix=a&matrix=b&matrix=c\napplication/x-www-form-urlencoded\n\n{}\n"));
});

it('skips empty raw query segments and treats a bare key as an empty value', function (): void {
    $fingerprinter = new Fingerprinter;
    $fingerprintFor = static fn (string $uri): string => $fingerprinter->fingerprint(Request::create($uri, 'POST', [], [], [], [], '{}'), 1048576);

    expect($fingerprintFor('/items?&flag&&a=1&'))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items?a=1&flag=\napplication/x-www-form-urlencoded\n\n{}\n"))
        ->and($fingerprintFor('/items?flag'))->toBe($fingerprintFor('/items?flag='));
});

it('keeps walking the query bag after an empty array, a nested list item and a numeric key', function (): void {
    $fingerprinter = new Fingerprinter;
    $request = Request::create('/items', 'POST', [], [], [], [], '{}');
    $request->server->remove('QUERY_STRING');
    $queryParameters = new ReflectionProperty($request->query, 'parameters');
    $queryParameters->setValue($request->query, [
        0 => 'zero',
        'empty' => [],
        'list' => [['y' => 'z'], 'x'],
        'tail' => 't',
    ]);

    expect($fingerprinter->fingerprint($request, 1048576))
        ->toBe('v2:sha256:'.hash('sha256', "POST\n/items?0=zero&empty=&list=x&list%5By%5D=z&tail=t\napplication/x-www-form-urlencoded\n\n{}\n"));
});

it('reads the raw query the way the app does: + is a space, %2B a plus', function (): void {
    // PHP and Symfony decode `+` as a space, so `a+b` and `a%2Bb` are different input.
    $fingerprinter = new Fingerprinter;
    $fingerprintOf = static fn (string $query): string => $fingerprinter->fingerprint(
        Request::create('/items?'.$query, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{}'),
        1048576,
    );

    expect($fingerprintOf('q=a+b'))->not->toBe($fingerprintOf('q=a%2Bb'))
        ->and($fingerprintOf('q=a+b'))->toBe($fingerprintOf('q=a%20b'))
        ->and($fingerprintOf('a+b=1'))->toBe($fingerprintOf('a%20b=1'))
        ->and($fingerprintOf('a+b'))->toBe($fingerprintOf('a%20b='));
});

it('is at fingerprint version 2 since + reads as a space', function (): void {
    // Records keep the version they were fingerprinted with (fingerprint_version column).
    expect(Fingerprinter::VERSION)->toBe(2);
});

it('fingerprints the media type, lower-cased and without its parameters', function (): void {
    // A JSON document and a merge patch with the same body are different operations.
    $fingerprinter = new Fingerprinter;
    $fingerprintOf = static fn (string $contentType): string => $fingerprinter->fingerprint(
        Request::create('/items', 'PATCH', [], [], [], ['CONTENT_TYPE' => $contentType], '{"status":"paid"}'),
        1048576,
    );

    expect($fingerprintOf('application/json'))->not->toBe($fingerprintOf('application/merge-patch+json'))
        ->and($fingerprintOf('application/json'))->toBe($fingerprintOf('Application/JSON; charset=utf-8'))
        ->and($fingerprintOf('application/merge-patch+json'))->toBe($fingerprintOf(' application/merge-patch+json ;charset=UTF-8'));
});

it('compares stored fingerprints by their form and fails closed on an unknown tag', function (): void {
    $current = 'v2:sha256:'.hash('sha256', 'request');

    expect(Fingerprinter::matchesStored($current, $current))->toBeTrue()
        ->and(Fingerprinter::matchesStored($current, 'v2:sha256:'.hash('sha256', 'other')))->toBeFalse()
        ->and(Fingerprinter::matchesStored('opaque', 'opaque'))->toBeTrue()
        ->and(Fingerprinter::matchesStored($current, 'v3:sha512:'.hash('sha512', 'request')))->toBeNull()
        ->and(Fingerprinter::matchesStored('v3:sha512:x', 'v3:sha512:x'))->toBeNull()
        ->and(Fingerprinter::matchesStored($current, null))->toBeNull();
});

it('rejects JSON object keys that the PHP object decoder cannot represent', function (): void {
    $request = Request::create('/items', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"\u0000key":1}');

    expect(fn () => (new Fingerprinter)->fingerprint($request, 1024))->toThrow(JsonException::class);
});

it('includes the full non-JSON content type when the raw body is available', function (): void {
    $request = static fn (string $contentType): Request => Request::create(
        '/items', 'POST', [], [], [], ['CONTENT_TYPE' => $contentType], 'item=1',
    );
    $fingerprinter = new Fingerprinter;

    expect($fingerprinter->fingerprint($request('text/plain; charset=UTF-8'), 1024, shouldUseJsonBody: false))
        ->toBe('v2:sha256:a1170253a0177e011265a890a2ced2a7b7e2c7e12c85023c41ac33b6ce9b5eb7')
        ->not->toBe($fingerprinter->fingerprint($request('text/plain; charset=US-ASCII'), 1024, shouldUseJsonBody: false))
        ->not->toBe($fingerprinter->fingerprint($request('multipart/form-data; boundary=example'), 1024, shouldUseJsonBody: false));

    $multipart = $request('multipart/form-data; boundary=example');

    expect($fingerprinter->fingerprint($multipart, 1024, shouldUseJsonBody: false))
        ->not->toBe($fingerprinter->fingerprint($request('multipart/form-data; boundary=other'), 1024, shouldUseJsonBody: false));
});

it('limits the declared size and the parsed fields when PHP consumes the multipart stream', function (): void {
    $request = static fn (array $fields, array $server): Request => Request::create(
        '/items', 'POST', $fields, [], [], $server + ['CONTENT_TYPE' => 'multipart/form-data; boundary=example'],
    );
    $fingerprinter = new Fingerprinter;

    expect($fingerprinter->fingerprint($request(['name' => 'ok'], ['CONTENT_LENGTH' => '128']), 128, shouldUseJsonBody: false))
        ->toBeString()
        ->and($fingerprinter->fingerprint($request([], ['CONTENT_LENGTH' => '']), 128, shouldUseJsonBody: false))
        ->toBeString()
        ->and(fn () => $fingerprinter->fingerprint($request(['name' => 'ok'], ['CONTENT_LENGTH' => '129']), 128, shouldUseJsonBody: false))
        ->toThrow(PayloadTooLargeException::class)
        ->and(fn () => $fingerprinter->fingerprint($request(['name' => str_repeat('a', 129)], []), 128, shouldUseJsonBody: false))
        ->toThrow(PayloadTooLargeException::class);

    $fields = ['name' => 'ok'];
    $fieldBytes = strlen(serialize($fields));

    expect($fingerprinter->fingerprint($request($fields, []), $fieldBytes, shouldUseJsonBody: false))
        ->toBeString()
        ->and(fn () => $fingerprinter->fingerprint($request($fields, []), $fieldBytes - 1, shouldUseJsonBody: false))
        ->toThrow(PayloadTooLargeException::class);
});

it('distinguishes client filenames and MIME types for identical multipart file bytes', function (): void {
    $source = UploadedFile::fake()->createWithContent('receipt.txt', 'paid');
    $request = static fn (string $name, string $mimeType): Request => Request::create(
        '/items',
        'POST',
        [],
        [],
        ['files' => ['optional' => null, 'receipt' => new UploadedFile($source->getPathname(), $name, $mimeType, test: true)]],
        ['CONTENT_TYPE' => 'multipart/form-data; boundary=example'],
    );
    $fingerprinter = new Fingerprinter;
    $original = $fingerprinter->fingerprint($request('receipt.txt', 'text/plain'), 1024, shouldUseJsonBody: false);

    expect($original)->not->toBe($fingerprinter->fingerprint($request('invoice.txt', 'text/plain'), 1024, shouldUseJsonBody: false))
        ->and($original)->not->toBe($fingerprinter->fingerprint($request('receipt.txt', 'application/octet-stream'), 1024, shouldUseJsonBody: false));
});

it('refuses to fingerprint uploads whose size or contents cannot be read', function (bool $hasSize): void {
    $source = UploadedFile::fake()->createWithContent('receipt.txt', 'paid');
    $file = new class($source->getPathname(), $hasSize) extends UploadedFile
    {
        public function __construct(string $pathname, private bool $hasSize)
        {
            parent::__construct($pathname, 'receipt.txt', 'text/plain', test: true);
        }

        public function getSize(): int|false
        {
            return $this->hasSize ? 4 : false;
        }

        public function getPathname(): string
        {
            return $this->hasSize ? parent::getPathname().'/missing' : parent::getPathname();
        }
    };

    $request = Request::create('/items', 'POST', [], [], ['file' => $file], ['CONTENT_TYPE' => 'multipart/form-data']);

    expect(fn () => (new Fingerprinter)->fingerprint($request, 1024, shouldUseJsonBody: false))
        ->toThrow(JsonException::class, 'An uploaded file cannot be fingerprinted.');
})->with([
    'unreadable size' => [false],
    'unreadable contents' => [true],
]);

it('refuses unexpected values in a multipart file bag', function (): void {
    $request = Request::create(
        '/items', 'POST', [], [], ['files' => ['receipt' => 'invalid']],
        ['CONTENT_TYPE' => 'multipart/form-data; boundary=example'],
    );

    expect(fn () => (new Fingerprinter)->fingerprint($request, 1024, shouldUseJsonBody: false))
        ->toThrow(JsonException::class, 'An uploaded file cannot be fingerprinted.');
});
