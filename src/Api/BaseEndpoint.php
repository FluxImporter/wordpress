<?php

declare(strict_types=1);

namespace FluxImporter\Api;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

abstract class BaseEndpoint
{
    public const NAMESPACE = 'flux-importer/v1';

    abstract public function register(): void;

    /**
     * @param string               $path   Route path relative to the plugin namespace.
     * @param array<string, mixed> $args   Route arguments (callback, methods, permission_callback, ...).
     * @param string               $method Default HTTP method when `$args` does not specify one.
     */
    protected function registerRoute(string $path, array $args, string $method = 'GET'): void
    {
        $args['methods'] = $args['methods'] ?? $method;
        $args['permission_callback'] = $args['permission_callback'] ?? fn (): bool => $this->checkPermission();

        register_rest_route(self::NAMESPACE, '/' . ltrim($path, '/'), $args);
    }

    protected function checkPermission(): bool
    {
        return self::canManageOptions();
    }

    /**
     * Whether the current user may use the plugin: `manage_options`, as the admin screens ask. The REST routes and the
     * agent tools (parity slice 14) share it. There is no filter (Task 24d): EmDash's routes need its Admin-only
     * `import:execute`, which a site can't widen, and the plan names one capability, so the routes, the tools and the
     * screens can never disagree about who may import.
     */
    public static function canManageOptions(): bool
    {
        return current_user_can('manage_options');
    }

    /**
     * A parameter of the route's path, such as `{id}` in `sources/{id}`; '' when it is not a string. Never a body or
     * query field of that name, which `get_param()` would prefer.
     *
     * @param WP_REST_Request<array<string, mixed>> $request
     */
    protected function routeParam(WP_REST_Request $request, string $name): string
    {
        $value = $request->get_url_params()[$name] ?? null;

        return is_string($value) ? $value : '';
    }

    protected function success(mixed $data, int $status = 200): WP_REST_Response
    {
        return new WP_REST_Response(['success' => true, 'data' => $data], $status);
    }

    /**
     * @param string               $code    Machine-readable error code.
     * @param string               $message Human-readable error message.
     * @param int                  $status  HTTP status code.
     * @param array<string, mixed> $data    Additional error data merged into the response.
     */
    protected function error(string $code, string $message, int $status = 400, array $data = []): WP_Error
    {
        $data['status'] = $status;
        return new WP_Error($code, $message, $data);
    }
}
