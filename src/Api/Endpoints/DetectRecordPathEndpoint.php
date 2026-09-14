<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use Error;
use FluxImporter\Api\BaseEndpoint;
use FluxImporter\Core\Exceptions\DetectorFactoryException;
use FluxImporter\Core\Exceptions\FileResolverException;
use FluxImporter\Detectors\DetectorFactory;
use FluxImporter\Storage\FileResolver;
use JsonException;
use RuntimeException;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

final class DetectRecordPathEndpoint extends BaseEndpoint
{
    public function __construct(
        private readonly DetectorFactory $factory,
        private readonly FileResolver $resolver
    ) {
    }

    public function register(): void
    {
        $this->registerRoute('detect-record-path', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $type = (string) ($request->get_param('type') ?? '');
        if ('' === $type) {
            return $this->error('type_required', 'The "type" field is required', 422);
        }
        $config = (array) ($request->get_param('config') ?? []);

        try {
            // resolveFromRequest(), never resolve(): `path` is a filesystem path and this
            // config is request data, so honouring one would report the shape of any file
            // the web server can read. See FileResolver::resolveFromRequest().
            $config     = $this->resolver->resolveFromRequest($config);
            $detector   = $this->factory->create($type, $config);
            $candidates = $detector->detect($config);
        } catch (FileResolverException $e) {
            return $this->error('file_resolution_failed', $e->getMessage(), 422);
        } catch (DetectorFactoryException $e) {
            return $this->error('unknown_type', $e->getMessage(), 404);
        } catch (RuntimeException | JsonException | Error $e) {
            // The two audited exception types above carry safe messages and pass through; anything
            // else a detector throws gets one fixed message instead of a 500. The bundled file
            // detectors swallow their own read failures, but the detector actually used is whatever
            // `flux_importer/detector_class` resolves, and a RuntimeException carrying "Unable to
            // read file: /absolute/path" must never reach the response.
            return $this->error('source_read_failed', 'That source could not be read.', 422);
        }

        return $this->success($candidates);
    }
}
