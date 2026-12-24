<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Jobs\Rules;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\Readers\ReaderFactory;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\SourceRepository;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\Presets;
use FluxImporter\Template\PublishWarnings;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateError;
use FluxImporter\Template\TemplateFiles;
use FluxImporter\Template\TemplateSize;
use FluxImporter\Template\TemplateValidator;
use FluxImporter\Template\ValueConverters;
use JsonException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/templates` (slice 1 S16, slice 5 T10): the list in EmDash's paged shape, one template, saving a
 * new one with the problems this site finds in it (`createTemplate`, plugin/templates.ts), saving and deleting at a
 * revision, and the template as a file (export, import). The rules live in `TemplateFiles`.
 *
 * `presets` and `presets/apply` (Wave 1 design appendix §2.5, §2.6) list the presets an add-on supplies through
 * `flux_importer/presets` and apply one to the data the wizard chose. Without one they answer `404 NO_PRESETS`.
 *
 * Saving and updating take `publishWarning: {insertedFilter?, dismissed?}`, what the wizard's WordPress publish
 * warning keeps beside the template (connectors.md §2.18.5, `PublishWarnings`); a body with only `revision` and
 * `publishWarning` saves it alone: the revision is checked and stays as it is, so schedules and dry runs pinned to it
 * still run. A row, and a list item, shows it as
 * `publishWarning: {filterInserted, dismissed}`; a list item also has `postStatus` (the `post_status` mapping or null)
 * and `publishAt`, for the schedule dialog.
 */
final class TemplatesEndpoint extends BaseEndpoint
{
    public const NAME_MAX = TemplateRepository::NAME_MAX;

    public const DESCRIPTION_MAX = 2000;

    /** The most bytes of JSON a route that takes a template reads: EmDash's `TEMPLATE_BODY_MAX_BYTES`. */
    public const BODY_MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(
        private readonly TemplateRepository $templates,
        private readonly TemplateValidator $validator,
        private readonly TemplateFiles $files,
        private readonly ReaderFactory $readers,
        private readonly FileRepository $uploads,
        private readonly SourceRepository $sources,
        private readonly StagedFiles $staged
    ) {
    }

    public function register(): void
    {
        // Two calls for one route: WordPress adds the second method's handler to the first.
        $this->registerRoute('templates', ['methods' => 'GET', 'callback' => [$this, 'list']]);
        $this->registerRoute('templates', ['methods' => 'POST', 'callback' => [$this, 'create']]);
        $this->registerRoute('templates/import', ['methods' => 'POST', 'callback' => [$this, 'import']]);
        $one = 'templates/(?P<id>[A-Za-z0-9-]+)';
        $this->registerRoute($one, ['methods' => 'GET', 'callback' => [$this, 'get']]);
        $this->registerRoute($one, ['methods' => 'PATCH', 'callback' => [$this, 'update']]);
        $this->registerRoute($one, ['methods' => 'DELETE', 'callback' => [$this, 'delete']]);
        $this->registerRoute($one . '/export', ['methods' => 'GET', 'callback' => [$this, 'export']]);
        $this->registerRoute('presets', ['methods' => 'GET', 'callback' => [$this, 'presets']]);
        $this->registerRoute('presets/apply', ['methods' => 'POST', 'callback' => [$this, 'applyPreset']]);
    }

    /**
     * `presets`: each preset's id, label, description and variants. Listing needs no add-on check, so the wizard can
     * show what is offered; applying one asks it. With `sourceKind`, only the presets offered for a source of that
     * kind (`Presets::offeredFor`), which may be none.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function presets(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $presets = Presets::registered();
        if ([] === $presets) {
            return $this->noPresets();
        }
        $sourceKind = $request->get_param('sourceKind');
        $items = [];
        foreach ($presets as $preset) {
            $file = $preset['file'];
            if (is_string($sourceKind) && ! Presets::offeredFor($file, $sourceKind)) {
                continue;
            }
            $items[] = [
                'id'          => $file['id'],
                'label'       => $file['label'],
                'description' => $file['description'],
                'variants'    => array_map(
                    static fn (array $v): array => ['id' => $v['id'], 'label' => $v['label']],
                    $file['variants'],
                ),
            ];
        }

        return new WP_REST_Response(['items' => $items]);
    }

    /**
     * `presets/apply` (appendix §2.5): `{preset, fileId | sourceId, postType?}`. The preset's `require` is asked
     * first, and its refusal answered with its status (403 when it names none) and `refusedBy: "extension"`. Then
     * the variant the data matches (`PRESET_NO_MATCH` when none does), answered with its `source` block; with
     * `postType`, also the template the preset gives there, the roles it left unmatched (`unmatched`) and each
     * one's label and mapping (`roles`).
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function applyPreset(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $presets = Presets::registered();
        if ([] === $presets) {
            return $this->noPresets();
        }
        $id = $request->get_param('preset');
        $found = is_string($id) ? ($presets[$id] ?? null) : null;
        if (null === $found) {
            return $this->error('PRESET_NOT_FOUND', 'No preset has this id', 404);
        }
        $refusal = ($found['require'])();
        if ($refusal instanceof WP_Error) {
            // Marked as the add-on's own refusal, whatever its status, so the wizard can say the preset is locked.
            $data = $refusal->get_error_data();
            $data = is_array($data) ? $data : [];
            $status = is_int($data['status'] ?? null) ? $data['status'] : 403;
            $refusal->add_data(['status' => $status, 'refusedBy' => 'extension'] + $data);
            return $refusal;
        }
        $preset = $found['file'];
        $postType = $request->get_param('postType');
        $target = ['entity' => 'post', 'postType' => $postType];
        if (null !== $postType && (! is_string($postType) || ! $this->validator->siteHasTarget($target))) {
            return $this->error('invalid_post_type', 'postType names no post type of this site', 400);
        }
        $path = $this->stagedPath($request);
        if ($path instanceof WP_Error) {
            return $path;
        }
        $variant = Presets::chooseVariant($preset, Presets::sample($preset, $path, $this->readers));
        if (null === $variant) {
            return $this->error('PRESET_NO_MATCH', Presets::noMatchMessage($preset), 400);
        }
        $answer = [
            'preset'  => ['id' => $preset['id'], 'label' => $preset['label']],
            'variant' => ['id' => $variant['id'], 'label' => $variant['label']],
            'source'  => $variant['template']['source'],
        ];
        if (null === $postType) {
            return new WP_REST_Response($answer);
        }
        $applied = Presets::apply($preset, $variant, $postType);
        $template = JsonValue::decodeTemplate(JsonValue::encode($applied['template']));
        $problems = array_map('strval', $this->validator->validate($template));
        if ([] !== $problems) {
            // A bug in the add-on's preset, which its own tests are there to catch.
            return $this->error('PRESET_INVALID', 'The preset gives a template with problems', 500, [
                'problems' => $problems,
            ]);
        }
        $answer['template'] = $applied['template'];
        // As EmDash answers: the unmatched role names, roles then taxonomy roles, and each one's label and its
        // variant mapping, ready to map by hand.
        $roles = [];
        foreach ($applied['unmatched'] as $role) {
            $taxonomy = ! isset($preset['roles'][$role]);
            $roles[$role] = [
                'label'   => ($taxonomy ? $preset['taxonomies'][$role] : $preset['roles'][$role])['label'],
                'mapping' => $variant['template'][$taxonomy ? 'taxonomies' : 'fields'][$role],
            ];
        }
        $answer['unmatched'] = $applied['unmatched'];
        $answer['roles'] = [] === $roles ? JsonValue::emptyObject() : $roles;

        return new WP_REST_Response($answer);
    }

    private function noPresets(): WP_Error
    {
        return $this->error('NO_PRESETS', 'No add-on offers presets on this site', 404);
    }

    /**
     * The staged data to apply a preset to, as `sample` names it: the upload `fileId`, or the last fetch of the saved
     * source `sourceId`.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    private function stagedPath(WP_REST_Request $request): string|WP_Error
    {
        $sourceId = $request->get_param('sourceId');
        if (is_string($sourceId) && '' !== $sourceId) {
            $row = $this->sources->find($sourceId);
            if (null === $row) {
                return $this->error('source_not_found', 'sourceId names no source', 404);
            }
            $fetch = $row['lastFetch'];
            $path = $fetch instanceof LastFetch ? $this->staged->path($fetch->stagedId) : null;

            return null === $path
                ? $this->error('not_fetched', 'The source has no fetched file; fetch it first', 409)
                : $path;
        }
        $fileId = $request->get_param('fileId');
        $file = is_numeric($fileId) ? $this->uploads->find((int) $fileId) : null;
        if (null === $file || ! is_file((string) $file['path'])) {
            return $this->error('file_not_found', 'fileId names no uploaded file', 404);
        }

        return (string) $file['path'];
    }

    public function list(): WP_REST_Response
    {
        $items = array_map([self::class, 'summary'], $this->templates->all());

        return new WP_REST_Response(['items' => $items, 'hasMore' => false, 'total' => count($items)]);
    }

    public function get(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $row = $this->templates->find($this->routeParam($request, 'id'));
        if (null === $row) {
            return $this->error('template_not_found', 'Template not found', 404);
        }

        return new WP_REST_Response($this->full($row));
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = $this->body($request);
        if ($body instanceof WP_Error) {
            return $body;
        }
        $name = is_string($body['name'] ?? null) ? $body['name'] : '';
        if (! TemplateRepository::validName($name)) {
            return $this->error('invalid_name', TemplateRepository::NAME_RULE, 400);
        }
        $description = $body['description'] ?? '';
        if (! is_string($description) || ValueConverters::utf16Length($description) > self::DESCRIPTION_MAX) {
            return $this->error('invalid_description', sprintf(
                'A description is text of at most %d characters',
                self::DESCRIPTION_MAX,
            ), 400);
        }
        if (! array_key_exists('template', $body)) {
            return $this->error('invalid_template', 'The template is missing', 400, ['problems' => []]);
        }
        $refusal = $this->warningProblem($body);
        if (null !== $refusal) {
            return $refusal;
        }
        try {
            $this->files->forSave($body['template']);
        } catch (TemplateError $e) {
            return $this->refused($e);
        }
        if (null !== $this->templates->findByName($name)) {
            return $this->error('name_taken', 'A template with this name exists', 409);
        }
        // The site check runs before the save: a check that throws leaves nothing saved.
        $template = Template::fromValidated(self::plain($body['template']));
        $check = [
            'problems' => array_map('strval', $this->validator->checkSite($template)),
            'warnings' => $this->validator->jobWarnings($template),
        ];
        $row = $this->templates->create($name, $description, $body['template']);
        if (null === $row) {
            return $this->error('name_taken', 'A template with this name exists', 409);
        }
        $warning = self::warningOf($body);
        if (null !== $warning) {
            PublishWarnings::save((string) $row['id'], $row['template'], $warning);
        }

        return new WP_REST_Response(['template' => $this->full($row), 'check' => $check], 201);
    }

    /**
     * `templates/import` (spec T2, T5): `{file, name?, remap?}`; 201 with the saved template and its check.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function import(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = $this->body($request);
        if ($body instanceof WP_Error) {
            return $body;
        }
        $name = $body['name'] ?? null;
        if (null !== $name && ! is_string($name)) {
            return $this->error('invalid_name', TemplateRepository::NAME_RULE, 400);
        }
        try {
            $result = $this->files->import($body['file'] ?? null, $name, $body['remap'] ?? null);
        } catch (TemplateError $e) {
            return $this->refused($e);
        }

        return new WP_REST_Response([
            'template' => $this->full($result->row),
            'check'    => [
                'problems' => array_map('strval', $result->problems),
                'warnings' => $result->warnings,
            ],
        ], 201);
    }

    /**
     * `templates/update` (spec T7): `{revision, name?, description?, template?, remap?}`.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function update(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = $this->body($request);
        if ($body instanceof WP_Error) {
            return $body;
        }
        $refusal = $this->warningProblem($body);
        if (null !== $refusal) {
            return $refusal;
        }
        $changes = array_intersect_key($body, array_flip(['name', 'description', 'template', 'remap']));
        $warning = self::warningOf($body);
        if ([] === $changes && null !== $warning) {
            // Only the publish warning, which lives beside the template: the revision is checked, not moved, so the
            // template's schedules and dry runs still run it.
            try {
                $row = $this->files->current($this->routeParam($request, 'id'), $body['revision'] ?? null);
            } catch (TemplateError $e) {
                return $this->refused($e);
            }
            PublishWarnings::save((string) $row['id'], $row['template'], $warning);

            return new WP_REST_Response([
                'template' => $this->full($row),
                'check'    => ['problems' => [], 'warnings' => []],
            ]);
        }
        try {
            $saved = $this->files->save($this->routeParam($request, 'id'), $body['revision'] ?? null, $changes);
        } catch (TemplateError $e) {
            return $this->refused($e);
        }
        $row = $saved['template'];
        $warning = self::warningOf($body);
        if (null !== $warning) {
            PublishWarnings::save((string) $row['id'], $row['template'], $warning);
        } else {
            PublishWarnings::lapse((string) $row['id'], $row['template']);
        }

        return new WP_REST_Response(['template' => $this->full($saved['template']), 'check' => $saved['check']]);
    }

    /**
     * `templates/delete` (spec T8): `?revision=n`.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function delete(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $given = $request->get_param('revision');
        $revision = is_numeric($given) && (string) (int) $given === (string) $given ? (int) $given : $given;
        try {
            $this->files->delete($this->routeParam($request, 'id'), $revision);
        } catch (TemplateError $e) {
            return $this->refused($e);
        }
        PublishWarnings::forget($this->routeParam($request, 'id'));

        return new WP_REST_Response(['deleted' => true]);
    }

    /**
     * `templates/export` (spec T1): `{filename, file}`.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function export(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        try {
            return new WP_REST_Response($this->files->export($this->routeParam($request, 'id')));
        } catch (TemplateError $e) {
            return $this->refused($e);
        }
    }

    /**
     * A request's `publishWarning` that `PublishWarnings::problem()` refuses, as the answer; null when it is absent or
     * fine.
     *
     * @param array<string, mixed> $body
     */
    private function warningProblem(array $body): ?WP_Error
    {
        if (! array_key_exists('publishWarning', $body)) {
            return null;
        }
        $problem = PublishWarnings::problem($body['publishWarning']);

        return null === $problem ? null : $this->error('invalid_publish_warning', $problem, 400);
    }

    private function refused(TemplateError $e): WP_Error
    {
        return $this->error($e->errorCode(), $e->getMessage(), $e->status(), $e->data());
    }

    /**
     * The request's `publishWarning` as an array (an empty JSON object may arrive as `stdClass`), or null without one.
     * `warningProblem()` has checked it.
     *
     * @param  array<string, mixed> $body
     * @return array<string, mixed>|null
     */
    private static function warningOf(array $body): ?array
    {
        $given = $body['publishWarning'] ?? null;
        if ($given instanceof \stdClass) {
            $given = get_object_vars($given);
        }

        return is_array($given) ? $given : null;
    }

    /**
     * The request's JSON with objects kept apart from arrays, at most BODY_MAX_BYTES: a larger body is refused before
     * it is decoded (EmDash answers 413 for it too).
     *
     * @return array<string, mixed>|WP_Error
     */
    private function body(WP_REST_Request $request): array|WP_Error
    {
        $size = strlen((string) $request->get_body());
        if ($size > self::BODY_MAX_BYTES) {
            return $this->error(TemplateSize::CODE, sprintf(
                'The request is %d bytes; at most %d are allowed',
                $size,
                self::BODY_MAX_BYTES,
            ), TemplateSize::STATUS);
        }
        try {
            $body = JsonValue::decodeTemplate((string) $request->get_body());
        } catch (JsonException) {
            $body = $request->get_json_params();
        }

        return is_array($body) && ! array_is_list($body) ? $body : [];
    }

    /**
     * EmDash's `TemplateSummary`: the row without its template, with what the list shows of it.
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function summary(array $row): array
    {
        $template = Template::fromValidated(self::plain($row['template']));
        $notes = $row['migration_notes'];

        return [
            'id'          => $row['id'],
            'name'        => $row['name'],
            'description' => $row['description'],
            'revision'    => $row['revision'],
            'format'      => $template->format(),
            'target'      => $template->target(),
            'owner'       => $template->owner(),
            // Parity slice 8 (Ruling 37): what the schedule dialog asks of a template that removes missing entries.
            'missing'     => self::missingRule($template),
            // connectors.md §2.18.5: what the schedule dialog's WordPress publish warning reads of the template.
            'postStatus'  => self::plain($row['template'])['fields']['post_status'] ?? null,
            'publishAt'   => null !== $template->publishAt(),
            'publishWarning' => PublishWarnings::of((string) $row['id'], $row['template']),
            // connectors.md §2.18.5 (D50): the schedule dialog checks the inserted filter is the source's own guard.
            'filter'      => $template->filter(),
            'needsRewrite' => is_array($notes) && true === ($notes['filterRewriteNeeded'] ?? false),
            'needsRemap'  => true === $row['needs_remap'],
            'notes'       => is_array($notes) ? count((array) ($notes['notes'] ?? [])) : 0,
            'createdAt'   => $row['created_at'],
            'updatedAt'   => $row['updated_at'],
        ];
    }

    /**
     * The template's `rules.missing` with its threshold filled in, or null.
     *
     * @return array{action: string, maxPercent: int}|null
     */
    private static function missingRule(Template $template): ?array
    {
        $rule = $template->rules()['missing'] ?? null;
        if (! is_array($rule)) {
            return null;
        }

        return [
            'action'     => (string) ($rule['action'] ?? ''),
            'maxPercent' => is_int($rule['maxPercent'] ?? null) ? $rule['maxPercent'] : Rules::MAX_PERCENT_DEFAULT,
        ];
    }

    /**
     * The row as the routes show it: `remap` is what the re-map step asks while it waits in the remap state.
     *
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function full(array $row): array
    {
        return [
            'id'             => $row['id'],
            'name'           => $row['name'],
            'description'    => $row['description'],
            'template'       => $row['template'],
            'revision'       => $row['revision'],
            'migrationNotes' => $row['migration_notes'],
            'needsRemap'     => true === $row['needs_remap'],
            'remap'          => $this->files->needsOf($row),
            'publishWarning' => PublishWarnings::of((string) $row['id'], $row['template']),
            'createdAt'      => $row['created_at'],
            'updatedAt'      => $row['updated_at'],
        ];
    }

    /**
     * The template as plain PHP arrays, as the engine reads it. A `map` keyed 0..n may arrive as a list; read it with
     * `ValueConverters::optionMatcher`, and cast keys to strings.
     *
     * @return array<string, mixed>
     */
    private static function plain(mixed $template): array
    {
        $plain = json_decode(JsonValue::encode($template), true);

        return is_array($plain) ? $plain : [];
    }
}
