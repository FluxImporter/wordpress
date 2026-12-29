<?php

declare(strict_types=1);

// Exception messages leave as JSON (REST), plain text (WP-CLI, logs, plain-text mail) or React text, never as
// HTML, so they are not HTML-escaped (Plugin Check).
// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

namespace FluxImporter\Api\Endpoints;

use Closure;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Schedules\Scheduler;
use FluxImporter\Schedules\ScheduleRepository;
use FluxImporter\Security\CredentialError;
use FluxImporter\Security\CredentialStore;
use FluxImporter\Sources\Provider\DescribesForm;
use FluxImporter\Sources\Provider\FetchRunner;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Provider\ProviderError;
use FluxImporter\Sources\Provider\ProviderForm;
use FluxImporter\Sources\Provider\ProviderRegistry;
use FluxImporter\Sources\Provider\SourceProviderInterface;
use FluxImporter\Sources\Readers\CsvReader;
use FluxImporter\Sources\Url\Paging;
use FluxImporter\Sources\Url\UrlProvider;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Template\PublishWarnings;
use FluxImporter\Template\TemplateValidator;
use RuntimeException;
use Throwable;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/sources` (spec U1, U3, U23; EmDash `sources/*`, `plugin/routes.ts:849-918`): list, create, get,
 * update, delete, and one step of a fetch. A URL source takes `url` and `credential`; a provider's source (`kind`)
 * takes `config`. Bodies are capped at 262,144 bytes (`SOURCE_BODY_MAX_BYTES`). `sources/kinds` lists the other kinds
 * with their forms (EmDash `sources/kinds`), and the add-ons' setups, for the admin's Sources dialog and wizard.
 * `sources/files` takes a `file` field's upload (connectors.md §2.8, Wave 5 train 5B).
 */
final class SourcesEndpoint extends BaseEndpoint
{
    public const BODY_MAX_BYTES = 262144;

    private const CAS_ATTEMPTS = 5;

    /** The warning of a save into a draft mode whose schedules couldn't be read (connectors.md §2.18.5, D72). */
    private const UNCHECKED_SCHEDULES = 'The schedules of this source couldn\'t be checked: turn Publish off in each '
        . 'one that publishes, so it saves drafts';

    /** A secret's name in `config.credentials`, such as `password` (`plugin/sources.ts:251`). */
    private const SECRET_NAME = '/^[A-Za-z][A-Za-z0-9_-]{0,63}$/D';

    /** The longest name an upload keeps, in bytes (a file name's limit on most file systems). */
    public const UPLOAD_NAME_MAX = 255;

    /**
     * Fired after a source is saved through these routes (created or updated), with its ID, its config, the config
     * before the save (null for a new source) and its kind; a URL source's config is `[]` and its kind `url`
     * (`connectors.md` §11.6). Flux Importer Pro manages a source's push settings from it.
     */
    public const SOURCE_SAVED = 'flux_importer_source_saved';

    /** Fired after a source is deleted through these routes, with its ID, the config it had and its kind. */
    public const SOURCE_DELETED = 'flux_importer_source_deleted';

    /** C0 and C1 controls, and the bidi marks, embeddings, overrides and isolates. */
    private const UPLOAD_NAME_CONTROLS = '/[\x{0000}-\x{001F}\x{007F}-\x{009F}\x{200E}\x{200F}'
        . '\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';

    /** @var Closure(string, string): bool */
    private readonly Closure $moveUpload;

    /**
     * @param Closure(string, string): bool|null $moveUpload How `sources/files` moves a request's upload; PHP's
     *                                                       `move_uploaded_file()`, for a file PHP received, by
     *                                                       default.
     */
    public function __construct(
        private readonly SourceRepository $sources,
        private readonly ProviderRegistry $providers,
        private readonly CredentialStore $credentials,
        private readonly FetchRunner $runner,
        private readonly ScheduleRepository $schedules,
        private readonly TemplateValidator $validator,
        ?Closure $moveUpload = null
    ) {
        $this->moveUpload = $moveUpload ?? static fn (string $from, string $to): bool =>
            is_uploaded_file($from) && move_uploaded_file($from, $to);
    }

    public function register(): void
    {
        $id = 'sources/(?P<id>[A-Za-z0-9-]+)';
        // Before `sources/{id}`, whose pattern takes "kinds" too: WordPress matches routes in the order they came.
        $this->registerRoute('sources/kinds', ['methods' => 'GET', 'callback' => [$this, 'kinds']]);
        // Before `sources/{id}` too, whose POST is an update.
        $this->registerRoute('sources/files', [
            'methods'             => 'POST',
            'callback'            => [$this, 'upload'],
            'permission_callback' => [$this, 'canUpload'],
        ]);
        // Two calls for one route: WordPress adds the second method's handler to the first.
        $this->registerRoute('sources', ['methods' => 'GET', 'callback' => [$this, 'list']]);
        $this->registerRoute('sources', ['methods' => 'POST', 'callback' => [$this, 'create']]);
        $this->registerRoute($id, ['methods' => 'GET', 'callback' => [$this, 'get']]);
        $this->registerRoute($id, ['methods' => 'POST, PUT, PATCH', 'callback' => [$this, 'update']]);
        $this->registerRoute($id, ['methods' => 'DELETE', 'callback' => [$this, 'delete']]);
        $this->registerRoute($id . '/fetch', ['methods' => 'POST', 'callback' => [$this, 'fetch']]);
    }

    public function list(): WP_REST_Response
    {
        $items = array_map([self::class, 'json'], $this->sources->all());

        return new WP_REST_Response(['items' => $items, 'hasMore' => false, 'total' => count($items)]);
    }

    /**
     * `GET sources/kinds`: `{kinds: [{kind, label, form}], setups: [{id, label, form, endpoint}]}`. `kinds` is EmDash
     * `sourceKinds()` (`plugin/routes.ts:406-416`); the URL source isn't listed, as the admin has its own form for it.
     * Each form is as `ProviderForm::of()` checks it, with its choice fields, `format` and `suggest` hints
     * (connectors.md §2.8), which the Sources dialog and the wizard read.
     * `setups` is WordPress's own: the add-ons' setup options (`ProviderRegistry::setups()`), which the Sources dialog
     * lists after the kinds.
     */
    public function kinds(): WP_REST_Response
    {
        $kinds = $this->providers->described();
        foreach ($kinds as $i => $kind) {
            foreach ($kind['form']['fields'] ?? [] as $j => $field) {
                if ('file' === ($field['type'] ?? null)) {
                    // The site's upload limit, which the dialog says and checks before it sends (connectors.md §2.8).
                    $kinds[$i]['form']['fields'][$j]['maxBytes'] = (int) wp_max_upload_size();
                }
            }
        }

        return new WP_REST_Response([
            'kinds'  => $kinds,
            'setups' => $this->providers->setups(),
        ]);
    }

    /**
     * Who may upload a `file` field's file: `manage_options`, as every source route, with the REST nonce
     * (`X-WP-Nonce`) of the admin's own screen, whatever else authenticates the request.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function canUpload(WP_REST_Request $request): bool|WP_Error
    {
        if (! self::canManageOptions()) {
            return false;
        }
        $nonce = $request->get_header('X-WP-Nonce');
        if (! is_string($nonce) || false === wp_verify_nonce($nonce, 'wp_rest')) {
            return $this->error('rest_cookie_invalid_nonce', 'The upload needs the admin screen\'s nonce', 403);
        }

        return true;
    }

    /**
     * `POST sources/files` (connectors.md §2.8): a multipart upload of `file` for the `file` field `field` of the
     * provider `kind`. The name must end in one of the field's `accept` extensions, whatever its case (`BAD_CONFIG`),
     * and the file must fit the site's upload limit, `wp_max_upload_size()` (`TOO_LARGE`, 413); either way nothing is
     * staged. Answers 201 with `{uploadId, name, bytes, sha256}`, the value the config holds under the field's name.
     * An upload no source names is deleted 24 hours later (`FileFields::sweep()`).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function upload(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $limit = (int) wp_max_upload_size();
        $tooLarge = $this->error('TOO_LARGE', sprintf(
            'The file is larger than this site\'s upload limit of %s',
            size_format($limit),
        ), 413);
        // A body past post_max_size reaches PHP with no fields and no files: say so rather than that nothing came.
        if ([] === $request->get_file_params() && self::bodyTooLarge($request)) {
            return $tooLarge;
        }
        $kind = $request->get_param('kind');
        $name = $request->get_param('field');
        $form = null;
        foreach ($this->providers->described() as $described) {
            if (is_string($kind) && $described['kind'] === $kind) {
                $form = $described['form'];
            }
        }
        if (! is_array($form)) {
            return $this->error('BAD_CONFIG', 'No source provider with a form is registered for this kind', 400);
        }
        $field = null;
        foreach ($form['fields'] as $candidate) {
            if ($candidate['name'] === $name && 'file' === $candidate['type']) {
                $field = $candidate;
            }
        }
        if (null === $field) {
            return $this->error('BAD_CONFIG', sprintf('The "%s" form has no such file field', $form['label']), 400);
        }
        $file = $request->get_file_params()['file'] ?? null;
        if (! is_array($file) || ! is_string($file['tmp_name'] ?? null) || ! is_string($file['name'] ?? null)) {
            return $this->error('BAD_CONFIG', 'No file was uploaded', 400);
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_OK);
        if (UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error) {
            return $tooLarge;
        }
        if (UPLOAD_ERR_OK !== $error || ! is_file($file['tmp_name'])) {
            return $this->error('upload_failed', 'The file did not arrive; try again', 400);
        }
        $original = wp_basename($file['name']);
        $ext = strtolower((string) strrchr($original, '.'));
        if (
            '' === $original || strlen($original) > self::UPLOAD_NAME_MAX || ! mb_check_encoding($original, 'UTF-8')
            // Control characters and bidi controls, which could make a name show another extension than its own.
            || 1 === preg_match(self::UPLOAD_NAME_CONTROLS, $original)
            || ! in_array($ext, $field['accept'], true)
        ) {
            return $this->error('BAD_CONFIG', sprintf(
                '"%s" takes a file whose name ends in %s',
                $field['name'],
                implode(' or ', $field['accept']),
            ), 400);
        }
        clearstatcache(true, $file['tmp_name']);
        if ((int) filesize($file['tmp_name']) > $limit) {
            return $tooLarge;
        }
        try {
            $value = $this->runner->files()->stage($file['tmp_name'], $original, $this->moveUpload);
        } catch (RuntimeException $e) {
            return $this->error('upload_failed', $e->getMessage(), 400);
        }

        return new WP_REST_Response($value, 201);
    }

    /**
     * Whether the request's declared body is larger than PHP's `post_max_size`, which then drops every field and file.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private static function bodyTooLarge(WP_REST_Request $request): bool
    {
        $length = (int) $request->get_header('content_length');
        $max = wp_convert_hr_to_bytes((string) ini_get('post_max_size'));

        return $max > 0 && $length > $max;
    }

    public function get(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $row = $this->sources->find($this->routeParam($request, 'id'));

        return null === $row ? $this->notFound() : new WP_REST_Response(self::json($row));
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = $this->body($request);
        if ($body instanceof WP_Error) {
            return $body;
        }
        $name = $body['name'] ?? null;
        if (! is_string($name) || ! self::validName($name)) {
            return $this->invalid('A source name is 1-100 characters');
        }
        $kind = $body['kind'] ?? UrlProvider::KIND;
        if (! is_string($kind) || 1 !== preg_match(ProviderRegistry::KIND, $kind)) {
            return $this->invalid('Source kinds are 1-64 characters from a-z, 0-9 and -');
        }
        $delimiter = $body['delimiter'] ?? null;
        if (null !== $delimiter && null !== CsvReader::delimiterProblem($delimiter)) {
            return $this->invalid((string) CsvReader::delimiterProblem($delimiter));
        }
        try {
            $fields = UrlProvider::KIND === $kind ? $this->urlFields($body) : $this->providerFields($kind, $body);
        } catch (ProviderError $e) {
            return $this->fromProvider($e);
        }
        if ($fields instanceof WP_Error) {
            return $fields;
        }
        if (null !== $this->sources->findByName($name)) {
            return $this->taken($name);
        }
        $fields['name'] = $name;
        if (is_string($delimiter)) {
            $fields['delimiter'] = $delimiter;
        }
        $row = $this->sources->create($fields);
        if (null === $row) {
            return $this->taken($name);
        }
        self::announce(
            self::SOURCE_SAVED,
            (string) $row['id'],
            (array) ($row['config'] ?? []),
            null,
            (string) $row['kind'],
        );

        return new WP_REST_Response(self::json($row), 201);
    }

    /**
     * Changing the URL or the credential (a provider's source: its config) clears `lastFetch`, `lastError` and the
     * fetch under way, and deletes their files (spec U3, `plugin/sources.ts:388-456`). A key a fetch pinned stays
     * pinned while the new config keeps its value; one the config drops (the admin's Forget) or changes is no longer
     * pinned (`plugin/sources.ts:447-452`). A change into a draft mode sets the source's schedules to save drafts
     * (`draftSchedules()`), in the same request right after the source's write, not atomically with it: the answer
     * names them in `draftedSchedules` (`{id, name, revision}`), and one it couldn't write, or schedules it couldn't
     * read, in `warnings`.
     */
    public function update(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = $this->body($request);
        if ($body instanceof WP_Error) {
            return $body;
        }
        $first = $this->sources->find($this->routeParam($request, 'id'));
        if (null === $first) {
            return $this->notFound();
        }
        $patch = [];
        if (array_key_exists('name', $body)) {
            if (! is_string($body['name']) || ! self::validName($body['name'])) {
                return $this->invalid('A source name is 1-100 characters');
            }
            $other = $this->sources->findByName($body['name']);
            if (null !== $other && $other['id'] !== $first['id']) {
                return $this->taken($body['name']);
            }
            $patch['name'] = $body['name'];
        }
        if (array_key_exists('delimiter', $body)) {
            if (null !== $body['delimiter'] && null !== CsvReader::delimiterProblem($body['delimiter'])) {
                return $this->invalid((string) CsvReader::delimiterProblem($body['delimiter']));
            }
            $patch['delimiter'] = $body['delimiter'];
        }
        try {
            $setup = $this->setupPatch($first, $body);
        } catch (ProviderError $e) {
            return $this->fromProvider($e);
        }
        if ($setup instanceof WP_Error) {
            return $setup;
        }
        $patch = array_merge($patch, $setup);

        for ($attempt = 0; $attempt < self::CAS_ATTEMPTS; $attempt++) {
            $row = 0 === $attempt ? $first : $this->sources->find((string) $first['id']);
            if (null === $row) {
                return $this->notFound();
            }
            $reconfigured = false;
            foreach (['url', 'credential', 'config'] as $key) {
                $reconfigured = $reconfigured
                    || (array_key_exists($key, $patch) && wp_json_encode($patch[$key]) !== wp_json_encode($row[$key]));
            }
            $write = $reconfigured ? $patch + ['lastFetch' => null, 'lastError' => null, 'fetchState' => null] : $patch;
            if (array_key_exists('config', $patch) && [] !== ($row['pinnedKeys'] ?? [])) {
                $write['pinnedKeys'] = self::keptPins($row, (array) $patch['config']);
            }
            $saved = $this->sources->update((string) $row['id'], (int) $row['revision'], $write);
            if (null !== $saved) {
                if ($reconfigured) {
                    $this->runner->discard($row['fetchState']);
                    if ($row['lastFetch'] instanceof LastFetch) {
                        $this->runner->deleteIfUnused($row['lastFetch']->stagedId);
                    }
                }
                if (array_key_exists('config', $patch)) {
                    // A file field's upload replaced goes (connectors.md §2.8 "Retention").
                    $this->runner->files()->release($row['config'], $saved['config']);
                }
                $drafted = $this->draftSchedules($row, $saved);
                self::announce(
                    self::SOURCE_SAVED,
                    (string) $saved['id'],
                    (array) ($saved['config'] ?? []),
                    (array) ($row['config'] ?? []),
                    (string) $saved['kind'],
                );
                $warnings = null === $drafted
                    ? [self::UNCHECKED_SCHEDULES]
                    : array_map(
                        static fn (array $s): string => sprintf(
                            'Schedule %s (%s) still publishes: turn Publish off in it, so it saves drafts',
                            $s['name'],
                            $s['id'],
                        ),
                        $drafted['failed'],
                    );
                return new WP_REST_Response(
                    self::json($saved)
                    + ([] === ($drafted['drafted'] ?? []) ? [] : ['draftedSchedules' => $drafted['drafted'] ?? []])
                    + ([] === $warnings ? [] : ['warnings' => $warnings]),
                );
            }
        }

        return $this->error('conflict', 'The source kept changing; try again', 409);
    }

    /**
     * Sets a source's schedules to drafts (connectors.md §2.18.5, D72): a save that moves a provider's source into a
     * draft mode (`PublishWarnings::DRAFT_MODES`) sets every schedule of the source with Publish on to Publish off, as
     * a schedule edit (its revision moves on), so a schedule saved before the change doesn't publish drafts. A save
     * that keeps the mode, or leaves a draft mode, touches no schedule, and one that turned Publish off or moved to
     * another source meanwhile is left as it is. A job already running keeps its `publish`. `$before` is the row the
     * save's compare-and-set replaced, so the change is judged against the source as it was at the write.
     *
     * @param  array<string, mixed> $before The row the save replaced.
     * @param  array<string, mixed> $saved  The row saved.
     * @return array{
     *     drafted: list<array{id: string, name: string, revision: int}>,
     *     failed: list<array{id: string, name: string}>
     * }|null The schedules set to drafts (with their new revision) and those that kept changing; null when they
     *        couldn't be read or written at all.
     */
    private function draftSchedules(array $before, array $saved): ?array
    {
        try {
            return $this->draftSchedulesOf($before, $saved);
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @param  array<string, mixed> $before
     * @param  array<string, mixed> $saved
     * @return array{
     *     drafted: list<array{id: string, name: string, revision: int}>,
     *     failed: list<array{id: string, name: string}>
     * }
     */
    private function draftSchedulesOf(array $before, array $saved): array
    {
        $result = ['drafted' => [], 'failed' => []];
        $kind = (string) $saved['kind'];
        if (
            UrlProvider::KIND === $kind
            || PublishWarnings::DRAFT_MODE !== PublishWarnings::guardKeyOf($kind, $saved['config'] ?? null)
            || PublishWarnings::DRAFT_MODE === PublishWarnings::guardKeyOf($kind, $before['config'] ?? null)
        ) {
            return $result;
        }
        foreach ($this->schedules->usingSource((string) $saved['id']) as $listed) {
            if (true !== $listed['publish']) {
                continue;
            }
            $named = ['id' => (string) $listed['id'], 'name' => (string) $listed['name']];
            $revision = $this->draftSchedule($listed, (string) $saved['id']);
            if (is_int($revision)) {
                $result['drafted'][] = $named + ['revision' => $revision];
            } elseif (null === $revision) {
                $result['failed'][] = $named;
            }
        }

        return $result;
    }

    /**
     * Turns Publish off in one schedule of the source, compare-and-set on its version: its new revision when written,
     * false when it no longer publishes or reads the source, null when it kept changing.
     *
     * @param array<string, mixed> $schedule The schedule as listed.
     */
    private function draftSchedule(array $schedule, string $sourceId): int|false|null
    {
        $id = (string) $schedule['id'];
        for ($attempt = 0; $attempt < self::CAS_ATTEMPTS; $attempt++) {
            if (true !== $schedule['publish'] || $schedule['sourceId'] !== $sourceId) {
                return false;
            }
            $written = $this->schedules->write($id, (int) $schedule['version'], [
                'publish'   => false,
                'revision'  => (int) $schedule['revision'] + 1,
                'updatedAt' => Scheduler::iso(microtime(true)),
                'updatedBy' => get_current_user_id(),
            ]);
            if (null !== $written) {
                return (int) $written['revision'];
            }
            $schedule = $this->schedules->find($id);
            if (null === $schedule) {
                return false;
            }
        }

        return null;
    }

    public function delete(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $row = $this->sources->find($this->routeParam($request, 'id'));
        if (null === $row) {
            return $this->notFound();
        }
        // EmDash Ruling 10: a schedule's source stays until the schedule changes or goes (slice 4, spec C13).
        $using = array_slice($this->schedules->usingSource((string) $row['id']), 0, 5);
        if ([] !== $using) {
            return $this->error('source_in_use', sprintf(
                'Source %s is used by schedule(s) %s; delete or change them first',
                $row['name'],
                implode(', ', array_column($using, 'name')),
            ), 409, ['scheduleIds' => array_column($using, 'id')]);
        }
        if (! $this->sources->delete((string) $row['id'], (int) $row['revision'])) {
            return $this->notFound();
        }
        $this->runner->discard($row['fetchState']);
        if ($row['lastFetch'] instanceof LastFetch) {
            $this->runner->deleteIfUnused($row['lastFetch']->stagedId);
        }
        $this->runner->files()->release($row['config'], null);
        self::announce(
            self::SOURCE_DELETED,
            (string) $row['id'],
            (array) ($row['config'] ?? []),
            (string) $row['kind'],
        );

        return new WP_REST_Response(['deleted' => true]);
    }

    /**
     * Fires a source action once the save or delete is done. A listener that throws is logged; the save stands, and
     * the route answers as it would have.
     *
     * @param non-empty-string $hook
     * @param mixed            ...$args The action's arguments after the source's ID.
     */
    private static function announce(string $hook, string $id, mixed ...$args): void
    {
        try {
            do_action($hook, $id, ...$args);
        } catch (Throwable $e) {
            // The class only: the free core can't vouch that an add-on's message holds no token or upstream text.
            // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
            error_log(sprintf('Flux Importer: source %s: a listener of %s failed (%s)', $id, $hook, $e::class));
        }
    }

    /**
     * One step of the source's fetch (`sources/fetch`): `{done: false, step, bytes}` while there is more, then
     * EmDash's `FetchOutcome` with `done: true`. Call again while `done` is false. A `source` block with
     * `paging` (a template's) fetches a URL source's every page; `pagesRead` says how many a fetch read.
     *
     * Two codes differ only in case (review M6): `invalid_source` (with `data.problems`) is a `source` block the
     * template validator refuses; `INVALID_SOURCE` is a provider error (spec U20), a page whose content can't be read.
     * Tell them apart by `data.problems`, not by comparing the codes without case.
     */
    public function fetch(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $force = $request->get_param('force');
        // A template's `source` block: its paging fetches every page as one feed (`template-format.md` §10).
        $block = $request->get_param('source');
        $paged = null;
        if (null !== $block) {
            $problems = is_array($block) && ! array_is_list($block)
                ? $this->validator->sourceProblems($block)
                : ['source: Invalid input: expected object'];
            if ([] !== $problems) {
                return $this->error('invalid_source', 'The source block is invalid', 400, ['problems' => $problems]);
            }
            $paged = Paging::of($block);
        }
        try {
            $outcome = $this->runner->step(
                $this->routeParam($request, 'id'),
                true === $force || (is_string($force) && rest_sanitize_boolean($force)),
                // A web request: a resumable download yields under a proxy's timeout (slice 4, spec C15).
                FetchRunner::WEB_YIELD_SECONDS,
                $paged,
            );
        } catch (ProviderError $e) {
            return $this->fromProvider($e);
        }

        return new WP_REST_Response($outcome->toArray());
    }

    /**
     * The row as the API shows it: EmDash's `SourceRow` (`plugin/sources.ts:36-76`, `pinnedKeys` included when a fetch
     * pinned any) with `delimiter` and, while a fetch is between steps, `fetching`. `lastFetch.state` is never shown.
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function json(array $row): array
    {
        $out = ['id' => $row['id'], 'name' => $row['name']];
        if (UrlProvider::KIND !== $row['kind']) {
            $out['kind'] = $row['kind'];
            $out['config'] = $row['config'] ?? [];
            if ([] !== ($row['pinnedKeys'] ?? [])) {
                $out['pinnedKeys'] = $row['pinnedKeys'];
            }
        }
        foreach (['url', 'credential', 'delimiter'] as $key) {
            if (null !== $row[$key]) {
                $out[$key] = $row[$key];
            }
        }
        if ($row['lastFetch'] instanceof LastFetch) {
            $fetch = $row['lastFetch']->toArray();
            unset($fetch['state']);
            $out['lastFetch'] = $fetch;
        }
        if (is_array($row['lastError'])) {
            $out['lastError'] = $row['lastError'];
        }
        if (is_array($row['fetchState'])) {
            $out['fetching'] = [
                'step'      => (int) ($row['fetchState']['step'] ?? 0),
                'startedAt' => LastFetch::iso((float) ($row['fetchState']['startedAt'] ?? 0)),
            ];
        }
        $out['createdAt'] = self::iso((string) $row['createdAt']);
        $out['updatedAt'] = self::iso((string) $row['updatedAt']);

        return $out;
    }

    /**
     * The row's pinned keys that `$config` keeps with the same value.
     *
     * @param  array<string, mixed> $row
     * @param  array<string, mixed> $config
     * @return list<string>
     */
    private static function keptPins(array $row, array $config): array
    {
        $stored = is_array($row['config']) ? $row['config'] : [];

        return array_values(array_filter(
            $row['pinnedKeys'],
            static fn (string $key): bool => array_key_exists($key, $config) && array_key_exists($key, $stored)
                && wp_json_encode($config[$key]) === wp_json_encode($stored[$key]),
        ));
    }

    /**
     * @param  array<string, mixed> $body
     * @return array<string, mixed>|WP_Error
     * @throws ProviderError URL_BLOCKED.
     */
    private function urlFields(array $body): array|WP_Error
    {
        if (array_key_exists('config', $body)) {
            return $this->invalid('A URL source takes no config');
        }
        $url = $body['url'] ?? null;
        if (! is_string($url) || '' === $url) {
            return $this->invalid('A URL source needs a url');
        }
        $fields = ['kind' => UrlProvider::KIND, 'url' => $this->urlProvider()->parseConfig(['url' => $url])['url']];
        $credential = $body['credential'] ?? null;
        if (null !== $credential) {
            $problem = $this->headerCredentialProblem($credential);
            if (null !== $problem) {
                return $problem;
            }
            $fields['credential'] = (string) $credential;
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed> $body
     * @return array<string, mixed>|WP_Error
     * @throws ProviderError From the provider's parseConfig, or BAD_CONFIG for its credentials.
     */
    private function providerFields(string $kind, array $body): array|WP_Error
    {
        $provider = $this->providers->get($kind);
        if (null === $provider) {
            return $this->error(
                'PROVIDER_MISSING',
                sprintf('No source provider is registered for kind "%s"', $kind),
                409,
            );
        }
        if (array_key_exists('url', $body) || array_key_exists('credential', $body)) {
            return $this->invalid(sprintf(
                'A source of kind "%s" takes config, not url or credential',
                $provider->kind(),
            ));
        }

        return ['kind' => $provider->kind(), 'config' => $this->parsedConfig($provider, $body['config'] ?? [])];
    }

    /**
     * The URL, credential or config an update changes.
     *
     * @param  array<string, mixed> $row
     * @param  array<string, mixed> $body
     * @return array<string, mixed>|WP_Error
     * @throws ProviderError URL_BLOCKED, BAD_CONFIG.
     */
    private function setupPatch(array $row, array $body): array|WP_Error
    {
        $patch = [];
        if (UrlProvider::KIND !== $row['kind']) {
            if (array_key_exists('url', $body) || array_key_exists('credential', $body)) {
                return $this->invalid(sprintf(
                    'A source of kind "%s" takes config, not url or credential',
                    $row['kind'],
                ));
            }
            if (array_key_exists('config', $body)) {
                $provider = $this->providers->get((string) $row['kind']);
                if (null === $provider) {
                    return $this->error('PROVIDER_MISSING', sprintf(
                        'No source provider is registered for kind "%s"',
                        $row['kind'],
                    ), 409);
                }
                $patch['config'] = $this->parsedConfig($provider, $body['config']);
            }
            return $patch;
        }
        if (array_key_exists('config', $body)) {
            return $this->invalid('A URL source takes no config');
        }
        if (array_key_exists('url', $body)) {
            if (! is_string($body['url']) || '' === $body['url']) {
                return $this->invalid('A URL source needs a url');
            }
            $patch['url'] = $this->urlProvider()->parseConfig(['url' => $body['url']])['url'];
        }
        if (array_key_exists('credential', $body)) {
            if (null !== $body['credential'] && $body['credential'] !== $row['credential']) {
                $problem = $this->headerCredentialProblem($body['credential']);
                if (null !== $problem) {
                    return $problem;
                }
            }
            $patch['credential'] = $body['credential'];
        }

        return $patch;
    }

    /**
     * A provider's `parseConfig`, then the `credentials` map it keeps: secret names to credentials that exist
     * (`plugin/sources.ts:240-288`). Anything else a provider throws is `PROVIDER_FAILED` (400).
     *
     * @return array<string, mixed>
     * @throws ProviderError BAD_CONFIG, PROVIDER_FAILED.
     */
    private function parsedConfig(SourceProviderInterface $provider, mixed $config): array
    {
        if (! is_array($config) || (array_is_list($config) && [] !== $config)) {
            throw ProviderError::badConfig('config must be an object');
        }
        try {
            $parsed = $provider->parseConfig($config);
        } catch (ProviderError $e) {
            throw $e;
        } catch (Throwable) {
            throw new ProviderError('PROVIDER_FAILED', 'The source provider could not read the config', 400);
        }
        $map = $parsed['credentials'] ?? [];
        if (! is_array($map) || (array_is_list($map) && [] !== $map)) {
            throw ProviderError::badConfig('credentials must map secret names to credential names');
        }
        foreach ($map as $secret => $name) {
            if (
                ! is_string($secret) || 1 !== preg_match(self::SECRET_NAME, $secret)
                || ! is_string($name) || 1 !== preg_match(CredentialStore::NAME, $name)
            ) {
                throw ProviderError::badConfig(
                    'credentials must map secret names (a letter, then letters, digits, _ or -) to credential names',
                );
            }
            if (! $this->credentials->has($name)) {
                throw ProviderError::badConfig(sprintf('Credential "%s" not found', $name));
            }
        }
        if ($provider instanceof DescribesForm) {
            try {
                $form = ProviderForm::of($provider->form());
            } catch (Throwable) {
                $form = null;
            }
            if (null !== $form) {
                $infoOf = fn (string $name): ?array => $this->credentials->info($name);
                ProviderForm::checkCredentials($form, $map, $infoOf);
            }
        }

        return $parsed;
    }

    private function headerCredentialProblem(mixed $name): ?WP_Error
    {
        if (! is_string($name) || 1 !== preg_match(CredentialStore::NAME, $name)) {
            return $this->invalid('Credential names are 1-64 characters from a-z, 0-9 and -');
        }
        try {
            $info = $this->credentials->info($name);
        } catch (CredentialError $e) {
            return $this->error($e->errorCode, $e->getMessage(), $e->status);
        }
        if (null === $info) {
            return $this->error('credential_not_found', sprintf('Credential "%s" not found', $name), 404);
        }
        if (in_array($info['kind'], CredentialStore::OAUTH_KINDS, true)) {
            // The URL source sends a Bearer token: not Shopify's, which goes in its own header (connectors.md §10.1).
            $profile = $info['fields']['profile'] ?? 'generic';
            $allowed = CredentialStore::OAUTH_CODE === $info['kind'] ? ['generic', 'google'] : ['generic'];
            return in_array($profile, $allowed, true) ? null : $this->invalid(sprintf(
                'Credential "%s" has the %s profile, which a URL source cannot send',
                $name,
                $profile,
            ));
        }
        if (CredentialStore::HEADER !== $info['kind']) {
            return $this->invalid(sprintf(
                'Credential "%s" is a secret, which a URL source cannot send; use a header credential',
                $name,
            ));
        }

        return null;
    }

    /**
     * The JSON body, at most 262,144 bytes.
     *
     * @return array<string, mixed>|WP_Error
     */
    private function body(WP_REST_Request $request): array|WP_Error
    {
        $raw = (string) $request->get_body();
        if (strlen($raw) > self::BODY_MAX_BYTES) {
            return $this->error('source_too_large', sprintf(
                'The request is %d bytes; at most %d are allowed',
                strlen($raw),
                self::BODY_MAX_BYTES,
            ), 413);
        }
        $body = $request->get_json_params();

        return is_array($body) && (! array_is_list($body) || [] === $body) ? $body : [];
    }

    private function urlProvider(): UrlProvider
    {
        $provider = $this->providers->get(UrlProvider::KIND);
        assert($provider instanceof UrlProvider);

        return $provider;
    }

    private static function validName(string $name): bool
    {
        $length = mb_strlen($name);

        return $length >= 1 && $length <= SourceRepository::NAME_MAX;
    }

    private static function iso(string $mysql): string
    {
        $time = strtotime($mysql . ' UTC');

        return false === $time ? $mysql : gmdate('Y-m-d\TH:i:s\Z', $time);
    }

    private function fromProvider(ProviderError $e): WP_Error
    {
        $data = [];
        if (null !== $e->responseStatus) {
            $data['responseStatus'] = $e->responseStatus;
        }
        if (null !== $e->remote) {
            $data['remote'] = $e->remote;
        }

        return $this->error($e->errorCode, $e->getMessage(), $e->httpStatus, $data);
    }

    private function invalid(string $message): WP_Error
    {
        return $this->error('invalid_source', $message, 400);
    }

    private function taken(string $name): WP_Error
    {
        return $this->error('name_taken', sprintf('A source named "%s" already exists', $name), 409);
    }

    private function notFound(): WP_Error
    {
        return $this->error('source_not_found', 'Source not found', 404);
    }
}
