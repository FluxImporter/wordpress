<?php

declare(strict_types=1);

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
     * @param string                 $filename The file name the browser saves it as.
     * @param Closure(resource):void $write    Writes the CSV to the stream it is given.
     */
    public function __construct(string $filename, private readonly Closure $write)
    {
        parent::__construct([], 200, [
            'Content-Type'        => 'text/csv; charset=utf-8',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
        ]);
    }

    /**
     * Writes the body to `$out`.
     *
     * @param resource $out
     */
    public function stream($out): void
    {
        ($this->write)($out);
    }

    /**
     * `rest_pre_serve_request`: streams a `CsvResponse` to the client and says it is served; any other answer is left
     * to WordPress. A `HEAD` request gets the headers only.
     */
    public static function serve(mixed $served, mixed $result, mixed $request): mixed
    {
        if (true === $served || ! $result instanceof self) {
            return $served;
        }
        if ($request instanceof WP_REST_Request && 'HEAD' === $request->get_method()) {
            return true;
        }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fopen, Generic.PHP.ForbiddenFunctions.Found
        $out = fopen('php://output', 'wb'); // The response body: WP_Filesystem has no output stream.
        if (false === $out) {
            return $served;
        }
        $result->stream($out);
        fclose($out); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_read_fclose

        return true;
    }
}
