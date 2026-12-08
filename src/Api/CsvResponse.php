<?php

declare(strict_types=1);

// Files that can be larger than memory are streamed in chunks with PHP's stream functions: WP_Filesystem only
// reads and writes whole files (Plugin Check).
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fclose

namespace FluxImporter\Api;

use Closure;
use WP_REST_Request;
use WP_REST_Response;

/**
 * A REST answer that is a CSV file, written straight to the client as it is made rather than encoded as JSON (parity
 * slice 12, the job log). The route returns it like any answer, so WordPress has checked the nonce and the capability
 * and sends its headers; `serve()`, on `rest_pre_serve_request`, then streams the body. Its data is an empty list, so
 * a filter that reads the data, such as `_fields`, finds nothing to break on.
 */
final class CsvResponse extends WP_REST_Response
{
    /**
     * @param string                                 $filename The file name the browser saves it as.
     * @param Closure(resource, Closure():void):void $write    Writes the CSV to the stream it is given, calling the
     *                                                         closure after each part so it goes on to the client.
     * @param array<string, string>                  $headers  More headers, such as `X-Flux-Log-Rows`.
     */
    public function __construct(string $filename, private readonly Closure $write, array $headers = [])
    {
        parent::__construct([], 200, [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
        ] + $headers);
    }

    /**
     * Writes the body to `$out`.
     *
     * @param resource              $out
     * @param (Closure():void)|null $sent Called after each part is written.
     */
    public function stream($out, ?Closure $sent = null): void
    {
        ($this->write)($out, $sent ?? static function (): void {
        });
    }

    /**
     * `rest_pre_serve_request`: streams a `CsvResponse` to the client and says it is served; any other answer is left
     * to WordPress. A `HEAD` request gets the headers only.
     *
     * Before the body: the time limit is lifted, as WooCommerce does for its exports (`wc_set_time_limit`), so a big
     * log isn't stopped part-way on a host with a short `max_execution_time`; and output buffers that are open and
     * still empty (PHP's own, or a caching plugin's) are ended, so each part reaches the client as it is written
     * rather than piling up in memory. A buffer that holds output, or can't be removed, is left alone.
     */
    public static function serve(mixed $served, mixed $result, mixed $request): mixed
    {
        if (true === $served || ! $result instanceof self) {
            return $served;
        }
        if ($request instanceof WP_REST_Request && 'HEAD' === $request->get_method()) {
            return true;
        }
        self::liftTimeLimit();
        while (ob_get_level() > 0) {
            $buffer = ob_get_status();
            if ('' !== ob_get_contents() || 0 === ((int) ($buffer['flags'] ?? 0) & PHP_OUTPUT_HANDLER_REMOVABLE)) {
                break;
            }
            ob_end_flush();
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen, Generic.PHP.ForbiddenFunctions.Found
        $out = fopen('php://output', 'wb'); // The response body: WP_Filesystem has no output stream.
        if (false === $out) {
            return $served;
        }
        $result->stream($out, static function (): void {
            flush();
        });
        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose

        return true;
    }

    /**
     * No time limit for the rest of the request, where the host allows it (WooCommerce's `wc_set_time_limit`).
     */
    public static function liftTimeLimit(): void
    {
        $disabled = (string) ini_get('disable_functions');
        if (function_exists('set_time_limit') && ! str_contains($disabled, 'set_time_limit')) {
            // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- a host may refuse it; the stream goes on.
            @set_time_limit(0);
        }
    }
}
