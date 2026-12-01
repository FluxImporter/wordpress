<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

use FluxImporter\Sources\Url\UrlProvider;

/**
 * The source kinds this site fetches: the built-in URL source, and what the filter `flux_importer/source_providers`
 * adds (Pro's connectors). A provider whose kind is `url`, isn't 1-64 characters from a-z, 0-9 and -, or was given
 * already is skipped with `_doing_it_wrong` (EmDash refuses them at start-up, `sources/provider.ts:207-233`; here
 * that would take the site down).
 */
final class ProviderRegistry
{
    public const FILTER = 'flux_importer/source_providers';

    public const KIND = '/^[a-z0-9-]{1,64}$/D';

    /** @var array<string, SourceProviderInterface> */
    private array $providers;

    /**
     * @param list<mixed> $others Providers of other kinds; anything else is skipped.
     */
    public function __construct(UrlProvider $url, array $others = [])
    {
        $this->providers = [UrlProvider::KIND => $url];
        foreach ($others as $provider) {
            $problem = $this->problem($provider);
            if (null !== $problem) {
                _doing_it_wrong(esc_html(self::FILTER), esc_html($problem), '0.1.0');
                continue;
            }
            /** @var SourceProviderInterface $provider */
            $this->providers[$provider->kind()] = $provider;
        }
    }

    /**
     * The URL provider and the filter's providers.
     */
    public static function forSite(UrlProvider $url): self
    {
        /** @var mixed $others */
        $others = apply_filters(self::FILTER, []);

        return new self($url, is_array($others) ? array_values($others) : []);
    }

    public function get(string $kind): ?SourceProviderInterface
    {
        return $this->providers[$kind] ?? null;
    }

    /**
     * @return list<string>
     */
    public function kinds(): array
    {
        return array_keys($this->providers);
    }

    private function problem(mixed $provider): ?string
    {
        if (! $provider instanceof SourceProviderInterface) {
            return 'A source provider must implement ' . SourceProviderInterface::class;
        }
        $kind = $provider->kind();
        if (UrlProvider::KIND === $kind) {
            return 'A source provider cannot use the kind "url", the built-in URL source\'s';
        }
        if (1 !== preg_match(self::KIND, $kind)) {
            return sprintf('The source provider kind "%s" is not 1-64 characters from a-z, 0-9 and -', $kind);
        }
        if (isset($this->providers[$kind])) {
            return sprintf('The source provider kind "%s" was given twice', $kind);
        }

        return null;
    }
}
