<?php

declare(strict_types=1);

namespace FluxImporter\Api\Endpoints;

use Closure;
use FluxImporter\Agent\AgentError;
use FluxImporter\Agent\AgentTools;
use FluxImporter\Agent\ToolCatalog;
use FluxImporter\Api\BaseEndpoint;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * `POST flux-importer/v1/agent/<tool>` (parity slice 14, spec D3): an agent tool over REST, as EmDash's tools are
 * plugin routes. The JSON body is the tool's input; the answer is its result, or its refusal as a `WP_Error` with the
 * status and `details`. The route's permission is the plugin's `manage_options` check, so an administrator's
 * application password works; the tool checks it again.
 */
final class AgentEndpoint extends BaseEndpoint
{
    /**
     * @param Closure(): AgentTools $tools Built on first use.
     */
    public function __construct(private readonly Closure $tools)
    {
    }

    public function register(): void
    {
        $this->registerRoute('agent/(?P<tool>[a-z_]+)', ['methods' => 'POST', 'callback' => [$this, 'handle']]);
    }

    /**
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    public function handle(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $tool = $this->routeParam($request, 'tool');
        if (! ToolCatalog::has($tool)) {
            return $this->error('unknown_tool', 'There is no such tool', 404);
        }
        $body = (string) $request->get_body();
        if (strlen($body) > AgentTools::REQUEST_MAX_BYTES) {
            return $this->error('too_large', sprintf(
                'The request is %d bytes; at most %d are allowed',
                strlen($body),
                AgentTools::REQUEST_MAX_BYTES,
            ), 413);
        }
        $input = '' === trim($body) ? null : json_decode($body, true);
        if ('' !== trim($body) && JSON_ERROR_NONE !== json_last_error()) {
            return $this->error('invalid_input', 'The body is not JSON', 400);
        }
        try {
            return new WP_REST_Response(($this->tools)()->call($tool, $input));
        } catch (AgentError $e) {
            return $e->toWpError();
        }
    }
}
