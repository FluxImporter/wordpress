<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Expressions\JsonValue;
use FluxImporter\Storage\Repositories\TemplateRepository;
use FluxImporter\Template\Template;
use FluxImporter\Template\TemplateSize;
use FluxImporter\Template\TemplateValidator;
use JsonException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/templates` (spec S16): the list in EmDash's paged shape, one template, and saving a new one with
 * the problems this site finds in it (`createTemplate`, plugin/templates.ts).
 */
final class TemplatesEndpoint extends BaseEndpoint
{
    public const NAME_MAX = TemplateRepository::NAME_MAX;

    public const DESCRIPTION_MAX = 2000;

    public function __construct(
        private readonly TemplateRepository $templates,
        private readonly TemplateValidator $validator
    ) {
    }

    public function register(): void
    {
        // Two calls for one route: WordPress adds the second method's handler to the first.
        $this->registerRoute('templates', ['methods' => 'GET', 'callback' => [$this, 'list']]);
        $this->registerRoute('templates', ['methods' => 'POST', 'callback' => [$this, 'create']]);
        $this->registerRoute('templates/(?P<id>[A-Za-z0-9-]+)', ['methods' => 'GET', 'callback' => [$this, 'get']]);
    }

    public function list(): WP_REST_Response
    {
        $items = array_map([self::class, 'summary'], $this->templates->all());

        return new WP_REST_Response(['items' => $items, 'hasMore' => false, 'total' => count($items)]);
    }

    public function get(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $row = $this->templates->find((string) $request->get_param('id'));
        if (null === $row) {
            return $this->error('template_not_found', 'Template not found', 404);
        }

        return new WP_REST_Response(self::full($row));
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $body = self::body($request);
        $name = is_string($body['name'] ?? null) ? $body['name'] : '';
        if (! self::validName($name)) {
            return $this->error('invalid_name', sprintf(
                'A template name is 1-%d characters, with no leading or trailing whitespace and no control characters',
                self::NAME_MAX,
            ), 400);
        }
        $description = $body['description'] ?? '';
        if (! is_string($description) || mb_strlen($description) > self::DESCRIPTION_MAX) {
            return $this->error('invalid_description', sprintf(
                'A description is text of at most %d characters',
                self::DESCRIPTION_MAX,
            ), 400);
        }
        if (! array_key_exists('template', $body)) {
            return $this->error('invalid_template', 'The template is missing', 400, ['problems' => []]);
        }
        $problems = $this->validator->validate($body['template']);
        if ([] !== $problems) {
            return $this->error('invalid_template', 'The template is invalid', 400, [
                'problems' => array_map('strval', $problems),
            ]);
        }
        $tooLarge = TemplateSize::problem($body['template']);
        if (null !== $tooLarge) {
            return $this->error(TemplateSize::CODE, $tooLarge, TemplateSize::STATUS);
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

        return new WP_REST_Response(['template' => self::full($row), 'check' => $check], 201);
    }

    /**
     * The request's JSON with objects kept apart from arrays.
     *
     * @return array<string, mixed>
     */
    private static function body(WP_REST_Request $request): array
    {
        try {
            $body = JsonValue::decodeTemplate((string) $request->get_body());
        } catch (JsonException) {
            $body = $request->get_json_params();
        }

        return is_array($body) && ! array_is_list($body) ? $body : [];
    }

    private static function validName(string $name): bool
    {
        $length = mb_strlen($name);

        return $length >= 1 && $length <= self::NAME_MAX
            && 1 !== preg_match('/^\s|\s$/u', $name)
            && 1 !== preg_match('/[\p{Cc}\p{Cf}]/u', $name);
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
            'needsRewrite' => is_array($notes) && true === ($notes['filterRewriteNeeded'] ?? false),
            'notes'       => is_array($notes) ? count((array) ($notes['notes'] ?? [])) : 0,
            'createdAt'   => $row['created_at'],
            'updatedAt'   => $row['updated_at'],
        ];
    }

    /**
     * @param  array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function full(array $row): array
    {
        return [
            'id'             => $row['id'],
            'name'           => $row['name'],
            'description'    => $row['description'],
            'template'       => $row['template'],
            'revision'       => $row['revision'],
            'migrationNotes' => $row['migration_notes'],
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
