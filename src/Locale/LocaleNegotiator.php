<?php

declare(strict_types=1);

namespace Qiick\HttpBasics\Locale;

use Illuminate\Http\Request;
use Qiick\HttpBasics\Contracts\DefaultLocaleResolverContract;
use Qiick\HttpBasics\Contracts\SupportedLocalesContract;

/**
 * @api Negotiates the request locale for web vs API routes.
 *
 * API routes: Accept-Language (capped) → principal → default → fallback.
 * Web: principal/user → cookie → default → fallback → en. Never Accept-Language.
 */
final class LocaleNegotiator
{
    public const string ATTRIBUTE = 'http_basics.locale';

    /**
     * RFC 7231 qvalue: 0[.0-3 digits] or 1[.0-3 zeros]. Rejects scientific
     * notation (`1e-1`) and leading-dot forms (`.5`).
     */
    private const string Q_VALUE_PATTERN = '/^(?:0(?:\.[0-9]{0,3})?|1(?:\.0{0,3})?)$/D';

    /** RFC 4647 basic ranges, allowing underscores for configured locale names. */
    private const string LANGUAGE_RANGE_PATTERN = '/\A(?:[a-z]{1,8}(?:-[a-z0-9]{1,8})*|\*)\z/D';

    public function __construct(
        private SupportedLocalesContract $supported,
        private DefaultLocaleResolverContract $default,
        private ApiRouteClassifier $apiRoutes,
        private string $cookieName = 'locale',
        private string $fallbackLocale = 'en',
        private int $maxHeaderBytes = 1024,
        private int $maxLanguages = 20,
    ) {}

    public function resolve(Request $request): LocaleResolutionData
    {
        $resolution = $this->apiRoutes->isApiRoute($request)
            ? $this->resolveApiRoute($request)
            : $this->resolveWeb($request);

        $request->attributes->set(self::ATTRIBUTE, $resolution);

        return $resolution;
    }

    /**
     * Called from product auth middleware after the global locale middleware has
     * entered and before it writes Content-Language (i.e. inside `$next`).
     * Only upgrades the locale when Accept-Language did not already win.
     * Preserves whether Accept-Language was read (for Vary).
     */
    public function applyPrincipalLocale(Request $request, ?string $principalLocale): void
    {
        if ($principalLocale === null || ! $this->isSupported($principalLocale)) {
            return;
        }

        $current = $request->attributes->get(self::ATTRIBUTE);

        if ($this->isHeaderResolution($current)) {
            return;
        }

        $didReadAcceptLanguage = $current instanceof LocaleResolutionData
            && $current->didReadAcceptLanguage;

        $request->attributes->set(
            self::ATTRIBUTE,
            new LocaleResolutionData($principalLocale, LocaleSourceEnum::Principal, $didReadAcceptLanguage),
        );
    }

    public function current(Request $request): LocaleResolutionData
    {
        $current = $request->attributes->get(self::ATTRIBUTE);

        if ($current instanceof LocaleResolutionData) {
            return $current;
        }

        return $this->resolve($request);
    }

    private function isHeaderResolution(mixed $current): bool
    {
        return $current instanceof LocaleResolutionData
            && $current->source === LocaleSourceEnum::Header;
    }

    private function resolveApiRoute(Request $request): LocaleResolutionData
    {
        // Accept-Language is a comma-separated field, including across field lines.
        $headerLines = $request->headers->all('Accept-Language');
        $didReadAcceptLanguage = $headerLines !== [];

        $fromHeader = $this->negotiateAcceptLanguage($didReadAcceptLanguage ? implode(',', $headerLines) : null);

        if ($fromHeader !== null) {
            return new LocaleResolutionData($fromHeader, LocaleSourceEnum::Header, true);
        }

        return $this->defaultChain($didReadAcceptLanguage);
    }

    private function resolveWeb(Request $request): LocaleResolutionData
    {
        $userLocale = $this->userLocale($request->user());

        if ($userLocale !== null && $this->isSupported($userLocale)) {
            return new LocaleResolutionData($userLocale, LocaleSourceEnum::Principal);
        }

        $cookie = $request->cookie($this->cookieName);

        if (is_string($cookie) && $this->isSupported($cookie)) {
            return new LocaleResolutionData($cookie, LocaleSourceEnum::Cookie);
        }

        return $this->defaultChain();
    }

    private function userLocale(mixed $user): ?string
    {
        $locale = is_object($user) ? ($user->locale ?? null) : null;

        // Empty means "no preference", even if '' slipped into the supported list.
        return is_string($locale) && $locale !== '' ? $locale : null;
    }

    private function defaultChain(bool $didReadAcceptLanguage = false): LocaleResolutionData
    {
        $default = $this->default->resolve();

        if ($this->isSupported($default)) {
            return new LocaleResolutionData($default, LocaleSourceEnum::Default, $didReadAcceptLanguage);
        }

        if ($this->isSupported($this->fallbackLocale)) {
            return new LocaleResolutionData($this->fallbackLocale, LocaleSourceEnum::Fallback, $didReadAcceptLanguage);
        }

        if ($this->isSupported('en')) {
            return new LocaleResolutionData('en', LocaleSourceEnum::Fallback, $didReadAcceptLanguage);
        }

        $available = $this->supported->all();

        if ($available === []) {
            return new LocaleResolutionData($this->fallbackLocale, LocaleSourceEnum::Fallback, $didReadAcceptLanguage);
        }

        return new LocaleResolutionData($available[0], LocaleSourceEnum::Fallback, $didReadAcceptLanguage);
    }

    /**
     * Negotiate a supported locale from a raw Accept-Language value, or null
     * when the header is absent, oversize, over-cap, empty after parse, or
     * matches nothing (including when only `*` remains but nothing is supported).
     */
    private function negotiateAcceptLanguage(mixed $raw): ?string
    {
        if (! is_string($raw)) {
            return null;
        }

        // Strict greater-than: a header of exactly maxHeaderBytes is still accepted.
        if (strlen($raw) > $this->maxHeaderBytes) {
            return null;
        }

        $rangeParts = $this->splitLanguageRangeParts($raw);

        // Cap counts raw ranges before q-parse / dedupe.
        if ($rangeParts === [] || count($rangeParts) > $this->maxLanguages) {
            return null;
        }

        $ranges = $this->languageRangeQualities($rangeParts);
        $wildcardQuality = $ranges['*'] ?? 0.0;
        unset($ranges['*']);
        arsort($ranges, SORT_NUMERIC);

        $available = $this->withoutExcludedLocales($this->supported->all(), array_keys($ranges, 0.0, true));

        foreach ($ranges as $tag => $quality) {
            if ($quality <= 0.0) {
                continue;
            }

            $match = $this->matchAvailable($tag, $available);

            if ($match !== null) {
                return $match;
            }
        }

        // A wildcard only wins when no explicit range matched.
        if ($wildcardQuality <= 0.0) {
            return null;
        }

        $default = $this->default->resolve();

        return in_array($default, $available, true) ? $default : ($available[0] ?? null);
    }

    /**
     * Non-empty comma-separated Accept-Language parts (before q-parse / dedupe).
     *
     * @return list<string>
     */
    private function splitLanguageRangeParts(string $header): array
    {
        $parts = [];

        foreach (explode(',', $header) as $part) {
            $trimmed = trim($part);

            if ($trimmed === '') {
                continue;
            }

            $parts[] = $trimmed;
        }

        return $parts;
    }

    /**
     * Keep zero-quality ranges for exclusions and discard malformed ranges.
     * Duplicate tags keep the highest quality across case and separator variants.
     *
     * @param  list<string>  $rangeParts
     * @return array<string, float>
     */
    private function languageRangeQualities(array $rangeParts): array
    {
        /** @var array<string, float> $scores */
        $scores = [];

        foreach ($rangeParts as $part) {
            $pieces = array_map(trim(...), explode(';', $part));
            $tag = array_shift($pieces);

            if (! is_string($tag) || $tag === '') {
                continue;
            }

            $quality = $this->parseQuality($pieces);

            if ($quality === null) {
                continue;
            }

            $tag = $this->normalizeTag($tag);

            if (preg_match(self::LANGUAGE_RANGE_PATTERN, $tag) !== 1) {
                continue;
            }

            $scores[$tag] = max($quality, $scores[$tag] ?? $quality);
        }

        return $scores;
    }

    /**
     * Apply exclusions before either exact or prefix matching, including wildcard selection.
     *
     * @param  list<string>  $available
     * @param  list<string>  $excludedRanges
     * @return list<string>
     */
    private function withoutExcludedLocales(array $available, array $excludedRanges): array
    {
        $eligible = [];

        foreach ($available as $locale) {
            $tag = $this->normalizeTag($locale);

            foreach ($excludedRanges as $range) {
                if ($tag === $range || str_starts_with($tag, $range.'-')) {
                    continue 2;
                }
            }

            $eligible[] = $locale;
        }

        return $eligible;
    }

    /**
     * @param  list<string>  $params
     */
    private function parseQuality(array $params): ?float
    {
        // The first q= parameter decides; a malformed one (empty included) drops the range.
        foreach ($params as $param) {
            if (str_starts_with(strtolower($param), 'q=')) {
                $rawQuality = substr($param, 2);

                return preg_match(self::Q_VALUE_PATTERN, $rawQuality) === 1 ? (float) $rawQuality : null;
            }
        }

        return 1.0;
    }

    /**
     * Match normalised tags exactly before trying language prefixes. Keep the
     * configured spelling for translation directories and application locale.
     *
     * @param  list<string>  $available
     */
    private function matchAvailable(string $tag, array $available): ?string
    {
        foreach ($available as $locale) {
            if ($this->normalizeTag($locale) === $tag) {
                return $locale;
            }
        }

        foreach ($available as $locale) {
            if ($this->isLanguagePrefixMatch($tag, $this->normalizeTag($locale))) {
                return $locale;
            }
        }

        return null;
    }

    private function normalizeTag(string $tag): string
    {
        return strtolower(str_replace('_', '-', $tag));
    }

    /**
     * True when one BCP-47-like tag is a hyphen-prefix of the other
     * (`de` ↔ `de-DE`), after `_`→`-` normalisation.
     */
    private function isLanguagePrefixMatch(string $left, string $right): bool
    {
        return str_starts_with($left, $right.'-')
            || str_starts_with($right, $left.'-');
    }

    private function isSupported(string $locale): bool
    {
        return in_array($locale, $this->supported->all(), true);
    }
}
