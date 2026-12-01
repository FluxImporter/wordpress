<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Importer\JobException;
use FluxImporter\Importer\JobRunner;
use FluxImporter\Sources\Provider\LastFetch;
use FluxImporter\Sources\StagedFiles;
use FluxImporter\Storage\Repositories\FileRepository;
use FluxImporter\Storage\Repositories\SourceRepository;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `flux-importer/v1/jobs` (spec S16): the list in EmDash's paged shape, creating a job from a template and an
 * uploaded file or a source's last fetch (parity slice 3, spec U24), running its next chunk, and reading it. Slice 6
 * replaces these with EmDash's jobs.
 */
final class JobsEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly JobRunner $jobs,
        private readonly FileRepository $files,
        private readonly SourceRepository $sources,
        private readonly StagedFiles $staged
    ) {
    }

    public function register(): void
    {
        // Two calls for one route: WordPress adds the second method's handler to the first.
        $this->registerRoute('jobs', ['methods' => 'GET', 'callback' => [$this, 'list']]);
        $this->registerRoute('jobs', ['methods' => 'POST', 'callback' => [$this, 'create']]);
        $this->registerRoute('jobs/(?P<id>\d+)', ['methods' => 'GET', 'callback' => [$this, 'get']]);
        $this->registerRoute('jobs/(?P<id>\d+)/run', ['methods' => 'POST', 'callback' => [$this, 'run']]);
    }

    public function list(): WP_REST_Response
    {
        $items = $this->jobs->recent();

        return new WP_REST_Response(['items' => $items, 'hasMore' => false, 'total' => count($items)]);
    }

    public function create(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $templateId = (string) ($request->get_param('templateId') ?? '');
        if ('' === $templateId) {
            return $this->error('invalid_options', 'templateId names the template to run', 400);
        }
        $sourceId = $request->get_param('sourceId');
        $options = [];
        if (null !== $sourceId && null !== $request->get_param('fileId')) {
            return $this->error('invalid_options', 'Give fileId or sourceId, not both', 400);
        }
        if (null !== $sourceId && ! is_string($sourceId)) {
            return $this->error('invalid_options', 'sourceId is the id of a source', 400);
        }
        if (null !== $sourceId) {
            $source = $this->sources->find($sourceId);
            if (null === $source) {
                return $this->error('source_not_found', 'sourceId names no source', 404);
            }
            $fetch = $source['lastFetch'];
            $path = $fetch instanceof LastFetch ? $this->staged->path($fetch->stagedId) : null;
            if (null === $path) {
                return $this->error('not_fetched', 'The source has no fetched file; fetch it first', 409);
            }
            if (is_string($source['delimiter'])) {
                $options['delimiter'] = $source['delimiter'];
            }
        } else {
            $file = $this->files->find((int) ($request->get_param('fileId') ?? 0));
            if (null === $file) {
                return $this->error('file_not_found', 'fileId names no uploaded file', 404);
            }
            $path = (string) $file['path'];
        }
        $delimiter = $request->get_param('delimiter');
        if (is_string($delimiter) && '' !== $delimiter) {
            $options['delimiter'] = $delimiter;
        }
        $publish = $request->get_param('publish');
        if (is_bool($publish)) {
            $options['publish'] = $publish;
        } elseif (is_scalar($publish)) {
            $options['publish'] = rest_sanitize_boolean((string) $publish);
        }
        try {
            return new WP_REST_Response($this->jobs->create($templateId, $path, $options), 201);
        } catch (JobException $e) {
            return $this->fromException($e);
        }
    }

    public function get(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $job = $this->jobs->get((int) $request->get_param('id'));

        return null === $job ? $this->error('job_not_found', 'Job not found', 404) : new WP_REST_Response($job);
    }

    public function run(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        try {
            return new WP_REST_Response($this->jobs->run((int) $request->get_param('id')));
        } catch (JobException $e) {
            return $this->fromException($e);
        }
    }

    private function fromException(JobException $e): WP_Error
    {
        return $this->error($e->errorCode, $e->getMessage(), $e->status, $e->data);
    }
}
