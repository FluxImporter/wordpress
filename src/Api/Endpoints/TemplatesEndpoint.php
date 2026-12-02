<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Jobs\Rules;
use FluxImporter\Storage\Repositories\TemplateRepository;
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
        private readonly TemplateFiles $files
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
        $changes = array_intersect_key($body, array_flip(['name', 'description', 'template', 'remap']));
        try {
            $saved = $this->files->save($this->routeParam($request, 'id'), $body['revision'] ?? null, $changes);
        } catch (TemplateError $e) {
            return $this->refused($e);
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

    private function refused(TemplateError $e): WP_Error
    {
        return $this->error($e->errorCode(), $e->getMessage(), $e->status(), $e->data());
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
