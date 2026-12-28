<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Sources\Provider;

use FluxImporter\Sources\Url\UrlProvider;
use InvalidArgumentException;
use Throwable;

/**
 * The source kinds this site fetches: the built-in URL source, and what the filter `flux_importer/source_providers`
 * adds (Pro's connectors). A provider whose kind is `url`, isn't 1-64 characters from a-z, 0-9 and -, was given
 * already, or declares a total outside 120 to 270 s (`DeclaresLimits`, connectors.md §6) is skipped with
 * `_doing_it_wrong` (EmDash refuses them at start-up, `sources/provider.ts:207-233`; here that would take the site
 * down).
 *
 * A provider that describes its config (`DescribesForm`) has its form checked once, the first time the kinds are
 * listed (`described()`), not while the registry is built: under WP-CLI that happens as the free plugin loads, before
 * a provider may translate its form's strings. A malformed form, or a `form()` that throws, is logged with
 * `_doing_it_wrong` and the kind is listed with `form: null`, so the admin can't create its sources, while its
 * existing sources still fetch.
 *
 * Setups (`flux_importer/source_setups`, `setups()`) are another way into the Sources dialog: a form whose values an
 * add-on's own REST route turns into a source of an existing kind, such as Pro's "SQL Server (through Flux Relay)",
 * which saves a `url` source (plan P16). They are listed after the kinds and checked the same way.
 */
final class ProviderRegistry
{
    public const FILTER = 'flux_importer/source_providers';

    public const SETUPS_FILTER = 'flux_importer/source_setups';

    /** A setup's REST route, without the leading slash: `<namespace>/v<n>/<path>`. */
    public const SETUP_ENDPOINT = '/^[a-z0-9-]+\/v[0-9]+(\/[A-Za-z0-9_-]+)+$/D';

    public const SETUP_ENDPOINT_MAX = 200;

    public const KIND = '/^[a-z0-9-]{1,64}$/D';

    /** @var array<string, SourceProviderInterface> */
    private array $providers;

    /** @var array<string, array<string, mixed>|null>|null Each other kind's checked form, once listed. */
    private ?array $forms = null;

    /** @var list<array{id: string, label: string, form: array<string, mixed>, endpoint: string}>|null */
    private ?array $setups = null;

    /**
     * @param list<mixed> $others Providers of other kinds; anything else is skipped.
     */
    public function __construct(UrlProvider $url, array $others = [])
    {
        $this->providers = [UrlProvider::KIND => $url];
        foreach ($others as $provider) {
            $problem = $this->problem($provider);
            if (null !== $problem) {
                _doing_it_wrong(esc_html(self::FILTER), esc_html($problem), '1.0.0');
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
        $kinds = [];
        foreach ($this->forms() as $kind => $form) {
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
     * The checked form of `$kind` (`ProviderForm::of()`), or null for the URL kind, a kind no provider has, and a
     * provider without a valid form.
     *
     * @return array<string, mixed>|null
     */
    public function form(string $kind): ?array
    {
        return $this->forms()[$kind] ?? null;
    }

    /**
     * Each other kind's checked form, read once.
     *
     * @return array<string, array<string, mixed>|null>
     */
    private function forms(): array
    {
        if (null === $this->forms) {
            $this->forms = [];
            foreach ($this->providers as $kind => $provider) {
                if (UrlProvider::KIND !== $kind) {
                    $this->forms[$kind] = $this->formOf($provider);
                }
            }
        }

        return $this->forms;
    }

    /**
     * The setups `flux_importer/source_setups` adds, for `GET sources/kinds`, in the order they were added: each
     * `{id, label, form, endpoint}`. `id` is 1-64 characters from a-z, 0-9 and -, given once; `label` is text of 1-100
     * characters; `form` is a provider form (`ProviderForm`); `endpoint` is the REST route the dialog POSTs
     * `{name, values}` to (`<namespace>/v<n>/<path>`, at most 200 characters). The route answers `{source, message?}`
     * with the source it saved, or an error whose code and message the dialog shows. A malformed setup is left out with
     * `_doing_it_wrong`, once, never fatally, and so is every setup when a listener throws. Read the first time the
     * kinds are listed, as forms are.
     *
     * @return list<array{id: string, label: string, form: array<string, mixed>, endpoint: string}>
     */
    public function setups(): array
    {
        if (null !== $this->setups) {
            return $this->setups;
        }
        $this->setups = [];
        try {
            /** @var mixed $given */
            $given = apply_filters(self::SETUPS_FILTER, []);
        } catch (Throwable) {
            // A listener that throws offers no setup, as a malformed entry doesn't: the dialog still opens.
            _doing_it_wrong(
                esc_html(self::SETUPS_FILTER),
                esc_html('A listener failed, so no setup is listed'),
                '1.0.0',
            );
            return $this->setups;
        }
        $ids = [];
        foreach (is_array($given) ? array_values($given) : [] as $i => $setup) {
            try {
                $checked = self::setup($setup);
                if (isset($ids[$checked['id']])) {
                    throw new InvalidArgumentException(sprintf('the id "%s" is given twice', $checked['id']));
                }
            } catch (InvalidArgumentException $e) {
                _doing_it_wrong(esc_html(self::SETUPS_FILTER), esc_html(sprintf(
                    'Source setup %d is left out: %s',
                    $i + 1,
                    $e->getMessage(),
                )), '1.0.0');
                continue;
            } catch (Throwable) {
                _doing_it_wrong(esc_html(self::SETUPS_FILTER), esc_html(sprintf(
                    'Source setup %d is left out: its form could not be read',
                    $i + 1,
                )), '1.0.0');
                continue;
            }
            $ids[$checked['id']] = true;
            $this->setups[] = $checked;
        }

        return $this->setups;
    }

    /**
     * @return array{id: string, label: string, form: array<string, mixed>, endpoint: string}
     * @throws InvalidArgumentException Saying what is wrong with it.
     */
    private static function setup(mixed $setup): array
    {
        if (! is_array($setup) || array_is_list($setup)) {
            throw new InvalidArgumentException('a setup must be an object with id, label, form and endpoint');
        }
        $id = $setup['id'] ?? null;
        if (! is_string($id) || 1 !== preg_match(self::KIND, $id)) {
            throw new InvalidArgumentException('its id must be 1-64 characters from a-z, 0-9 and -');
        }
        $label = $setup['label'] ?? null;
        if (
            ! is_string($label) || '' === trim($label) || ! mb_check_encoding($label, 'UTF-8')
            || mb_strlen($label) > ProviderForm::LABEL_MAX
        ) {
            throw new InvalidArgumentException(
                sprintf('its label must be text of 1 to %d characters', ProviderForm::LABEL_MAX),
            );
        }
        $endpoint = $setup['endpoint'] ?? null;
        if (
            ! is_string($endpoint) || strlen($endpoint) > self::SETUP_ENDPOINT_MAX
            || 1 !== preg_match(self::SETUP_ENDPOINT, $endpoint)
        ) {
            throw new InvalidArgumentException(sprintf(
                'its endpoint must be a REST route such as "my-plugin/v1/setup", at most %d characters',
                self::SETUP_ENDPOINT_MAX,
            ));
        }

        return [
            'id'       => $id,
            'label'    => $label,
            'form'     => ProviderForm::of($setup['form'] ?? null),
            'endpoint' => $endpoint,
        ];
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
        )), '1.0.0');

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
        if ($provider instanceof DeclaresLimits) {
            try {
                $total = $provider->totalSeconds();
            } catch (Throwable) {
                return sprintf('The source provider kind "%s" could not say its total time', $kind);
            }
            if ($total < DeclaresLimits::MIN_TOTAL_SECONDS || $total > DeclaresLimits::MAX_TOTAL_SECONDS) {
                return sprintf(
                    'The source provider kind "%s" declares a total of %d s; it must be from %d to %d s',
                    $kind,
                    $total,
                    DeclaresLimits::MIN_TOTAL_SECONDS,
                    DeclaresLimits::MAX_TOTAL_SECONDS,
                );
            }
        }

        return null;
    }
}
