<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use FluxImporter\Expressions\JsonValue;
use FluxImporter\Security\UrlGuard;
use FluxImporter\Sources\Provider\FetchLimits;
use FluxImporter\Sources\Provider\FetchStepInput;
use FluxImporter\Sources\Provider\FetchStepResult;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Url\Paging;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Template\Problem;
use FluxImporter\Template\TemplateValidator;
use RuntimeException;

/**
 * Runs one case of the shared `paging-cases.json` (emdash `docs/shared/fixtures/`) through the URL provider's paged
 * fetch steps and the template validator, and answers what EmDash's fixture writes: `{urls, headers, merged}`,
 * `{error, urls, headers}` or `{problems}`. The unit suite and the real-WordPress suite both run every case.
 *
 * WordPress never sends nor keeps a URL's fragment (the URL guard drops it as a source is saved and as each request is
 * made), so the URLs a request answers to are compared with the fixture's without their fragment; `PagingTest` checks
 * that the URLs paging builds keep it.
 */
final class PagingCases
{
    public const FIXTURE = __DIR__ . '/../Fixtures/shared/paging-cases.json';

    /**
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $cases = json_decode((string) file_get_contents(self::FIXTURE), true);
        if (! is_array($cases) || ! array_is_list($cases)) {
            throw new RuntimeException('paging-cases.json is not a list');
        }

        return $cases;
    }

    /**
     * Whether this PHP can turn an internationalised host into ASCII, as the URL guard needs (`intl`, or WordPress's
     * `IdnaEncoder`).
     */
    public static function canConvertHosts(): bool
    {
        return function_exists('idn_to_ascii') || class_exists(\WpOrg\Requests\IdnaEncoder::class);
    }

    /**
     * Whether the case needs an internationalised host converted.
     *
     * @param array<string, mixed> $case
     */
    public static function needsIdn(array $case): bool
    {
        return 1 === preg_match('/[^\x00-\x7f]/', (string) json_encode($case['source']['url'], JSON_UNESCAPED_UNICODE));
    }

    /**
     * What the case's fetch (or check) gives, in the fixture's terms.
     *
     * @param  array<string, mixed> $case
     * @return array<string, mixed>
     */
    public static function run(array $case, string $dir): array
    {
        $source = $case['source'];
        $block = array_filter(
            ['format' => $source['format'], 'records' => $source['records'] ?? null, 'paging' => $case['paging']],
            static fn (mixed $v): bool => null !== $v,
        );
        if (array_key_exists('problems', $case['expected'])) {
            return ['problems' => self::problems($block)];
        }
        $paged = Paging::of($block);
        if (null === $paged) {
            throw new RuntimeException('The case\'s source block does not page');
        }
        $server = new PageServer($case['pages']);
        $guard = new UrlGuard(false, static fn (string $host): array => ['93.184.216.34']);
        $provider = new UrlProvider($guard, $server);
        $config = $provider->parseConfig(['url' => (string) $source['url']]);
        $config['paged'] = $paged;
        $secrets = [];
        if (isset($case['credential']['header'])) {
            $config['credentialHeader'] = (string) $case['credential']['header'];
            $secrets['credential'] = 'case-secret-value';
        }
        $previous = null;
        if (isset($case['previous'])) {
            $previous = new LastFetch(
                '2026-11-30T12:00:00.000Z',
                200,
                $case['previous']['etag'] ?? null,
                $case['previous']['lastModified'] ?? null,
                str_repeat('0', 64),
                1,
                'gone',
            );
        }
        $part = $dir . '/case-' . bin2hex(random_bytes(4)) . '.part';
        $limits = new FetchLimits((int) ($case['maxBytes'] ?? 10_000_000), 20.0);
        $cursor = null;
        $answer = static fn (array $out): array => $out + [
            'urls' => array_column($server->requests, 'url'),
            'headers' => array_column($server->requests, 'headers'),
        ];
        try {
            for ($step = 0; $step < 2000; $step++) {
                $now = 1_700_000_000.0;
                $input = new FetchStepInput(
                    $config,
                    $secrets,
                    $previous,
                    false,
                    $cursor,
                    $part,
                    $limits,
                    static fn (): float => $now,
                );
                $result = $provider->fetchStep($input);
                if (FetchStepResult::MORE !== $result->kind) {
                    return $answer(['merged' => (string) file_get_contents($part)]);
                }
                $cursor = $result->cursor;
            }
            throw new RuntimeException('The fetch never ended');
        } catch (ProviderError $e) {
            return $answer(['error' => $e->errorCode]);
        } finally {
            if (is_file($part)) {
                unlink($part);
            }
        }
    }

    /**
     * The fixture's expected answer as WordPress compares it: URLs without their fragment.
     *
     * @param  array<string, mixed> $case
     * @return array<string, mixed>
     */
    public static function expected(array $case): array
    {
        $expected = $case['expected'];
        if (isset($expected['urls'])) {
            $expected['urls'] = array_map(
                static fn (string $url): string => (string) preg_replace('/#.*$/s', '', $url),
                $expected['urls'],
            );
        }
        ksort($expected);

        return $expected;
    }

    /**
     * The problem paths of a template whose source block is `$block`, sorted and without duplicates.
     *
     * @param  array<string, mixed> $block
     * @return list<string>
     */
    private static function problems(array $block): array
    {
        if ([] === ($block['paging'] ?? null)) {
            // The fixture's `{}`, which decoding it as arrays made a list.
            $block['paging'] = new \stdClass();
        }
        $template = ['version' => 1, 'source' => $block, 'key' => ['from' => 'id'], 'fields' => new \stdClass()];
        $problems = (new TemplateValidator(null, []))->validate(
            JsonValue::decodeTemplate(JsonValue::encode($template)),
        );
        $paths = array_values(array_unique(array_filter(
            array_map(static fn (Problem $p): string => $p->path, $problems),
            static fn (string $path): bool => str_starts_with($path, 'source'),
        )));
        sort($paths);

        return $paths;
    }
}
