<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\RequestId;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Context;
use Qiick\HttpBasics\Contracts\IdGeneratorContract;
use Qiick\HttpBasics\Contracts\TrustedProxyDetectorContract;
use Symfony\Component\HttpFoundation\Response;

/** @api */
final class RequestIdResolver
{
    public const string VISIBLE_CONTEXT_KEY = 'request_id';

    /**
     * @param  list<string>  $hiddenContextKeys  Optional dual-write aliases (e.g. externa).
     */
    public function __construct(
        private IdGeneratorContract $ids,
        private TrustedProxyDetectorContract $proxies,
        private RequestIdAcceptFromEnum $acceptFrom,
        private array $hiddenContextKeys = [],
        private string $provenanceContextKey = 'http_basics.request_id_source',
        private string $acceptPattern = RequestIdData::PATTERN,
    ) {}

    public function bind(Request $request): RequestIdData
    {
        $id = $this->resolve($request);

        $request->headers->set(RequestIdData::HEADER, $id->value);

        // Visible so Laravel's context processor logs it and queued jobs inherit it.
        Context::add(self::VISIBLE_CONTEXT_KEY, $id->value);

        foreach ($this->hiddenContextKeys as $key) {
            Context::addHidden($key, $id->value);
        }

        Context::addHidden($this->provenanceContextKey, $id->source->value);

        return $id;
    }

    public function echoInto(RequestIdData $id, Response $response): void
    {
        $response->headers->set(RequestIdData::HEADER, $id->value);
    }

    /**
     * Bound id, or null when nothing is bound (CLI / jobs without a prior HTTP bind).
     * Never throws: outbound callers treat null as "send no header".
     */
    public function current(): ?RequestIdData
    {
        $value = null;

        if (Context::has(self::VISIBLE_CONTEXT_KEY)) {
            $value = Context::get(self::VISIBLE_CONTEXT_KEY);
        }

        if (! is_string($value) || $value === '') {
            foreach ($this->hiddenContextKeys as $key) {
                if (Context::hasHidden($key)) {
                    $value = Context::getHidden($key);
                    break;
                }
            }
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        $sourceRaw = Context::hasHidden($this->provenanceContextKey)
            ? Context::getHidden($this->provenanceContextKey)
            : RequestIdSourceEnum::Generated->value;

        $source = is_string($sourceRaw)
            ? (RequestIdSourceEnum::tryFrom($sourceRaw) ?? RequestIdSourceEnum::Generated)
            : RequestIdSourceEnum::Generated;

        return new RequestIdData($value, $source);
    }

    private function resolve(Request $request): RequestIdData
    {
        if ($this->acceptFrom === RequestIdAcceptFromEnum::Never) {
            return new RequestIdData($this->ids->generate(), RequestIdSourceEnum::Generated);
        }

        /** @var list<string|null> $flat */
        $flat = [];

        foreach ($request->headers->all(RequestIdData::HEADER) as $value) {
            $flat[] = is_string($value) ? $value : null;
        }

        $incoming = RequestIdData::tryFromHeaderValues($flat, $this->acceptPattern);

        if ($incoming === null) {
            return new RequestIdData($this->ids->generate(), RequestIdSourceEnum::Generated);
        }

        if ($this->acceptFrom === RequestIdAcceptFromEnum::Any) {
            return new RequestIdData($incoming->value, RequestIdSourceEnum::Client);
        }

        if ($this->proxies->isTrusted($request)) {
            return new RequestIdData($incoming->value, RequestIdSourceEnum::TrustedProxy);
        }

        return new RequestIdData($this->ids->generate(), RequestIdSourceEnum::Generated);
    }
}
