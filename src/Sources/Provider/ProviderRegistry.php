<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Provider;

use FluxImporter\Sources\Url\UrlProvider;
use InvalidArgumentException;
use Throwable;

/**
 * The source kinds this site fetches: the built-in URL source, and what the filter `flux_importer/source_providers`
 * adds (Pro's connectors). A provider whose kind is `url`, isn't 1-64 characters from a-z, 0-9 and -, or was given
 * already is skipped with `_doing_it_wrong` (EmDash refuses them at start-up, `sources/provider.ts:207-233`; here
 * that would take the site down).
 *
 * A provider that describes its config (`DescribesForm`) has its form checked once, the first time the kinds are
 * listed (`described()`), not while the registry is built: under WP-CLI that happens as the free plugin loads, before
 * a provider may translate its form's strings. A malformed form, or a `form()` that throws, is logged with
 * `_doing_it_wrong` and the kind is listed with `form: null`, so the admin can't create its sources, while its
 * existing sources still fetch.
 */
final class ProviderRegistry
{
    public const FILTER = 'flux_importer/source_providers';

    public const KIND = '/^[a-z0-9-]{1,64}$/D';

    /** @var array<string, SourceProviderInterface> */
    private array $providers;

    /** @var array<string, array<string, mixed>|null>|null Each other kind's checked form, once listed. */
    private ?array $forms = null;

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

    /**
     * The kinds besides `url`, for `GET sources/kinds` (EmDash `sourceKinds()`, `plugin/routes.ts:406-416`): each
     * kind, its label (its form's, else the kind) and its form (null without a valid one), ordered by kind.
     *
     * @return list<array{kind: string, label: string, form: array<string, mixed>|null}>
     */
    public function described(): array
    {
        if (null === $this->forms) {
            $this->forms = [];
            foreach ($this->providers as $kind => $provider) {
                if (UrlProvider::KIND !== $kind) {
                    $this->forms[$kind] = $this->formOf($provider);
                }
            }
        }
        $kinds = [];
        foreach ($this->forms as $kind => $form) {
            $kinds[] = [
                'kind'  => (string) $kind,
                'label' => is_string($form['label'] ?? null) ? $form['label'] : (string) $kind,
                'form'  => $form,
            ];
        }
        usort($kinds, static fn (array $a, array $b): int => strcmp($a['kind'], $b['kind']));

        return $kinds;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function formOf(SourceProviderInterface $provider): ?array
    {
        if (! $provider instanceof DescribesForm) {
            return null;
        }
        try {
            return ProviderForm::of($provider->form());
        } catch (InvalidArgumentException $e) {
            $problem = $e->getMessage();
        } catch (Throwable) {
            $problem = 'form() failed';
        }
        _doing_it_wrong(esc_html(self::FILTER), esc_html(sprintf(
            'The source provider kind "%s" has a malformed form (%s), so the admin can\'t create its sources',
            $provider->kind(),
            $problem,
        )), '0.1.0');

        return null;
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
