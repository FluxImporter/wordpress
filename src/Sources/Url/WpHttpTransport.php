<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Url;

use Closure;
use CurlHandle;
use FluxImporter\Security\ResolvedUrl;
use WP_Error;
use WpOrg\Requests\Transport\Curl;

// The cURL handle is the one the WordPress HTTP API made; these options are set on it through `http_api_curl`.
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array

/**
 * One GET through the WordPress HTTP API (`wp_remote_get()`; spec U10, U12), so the site's own HTTP settings and
 * filters apply to it (`pre_http_request`, `http_request_args`, `WP_HTTP_BLOCK_EXTERNAL`, `http_api_debug`). What
 * the fetch needs on top, the API's own hooks add, for this request only (they are added before the call, check that
 * the request is this one, and are removed after it):
 *
 * - `requests-requests.before_request` makes the request use the API's cURL transport, so the next hook can apply;
 * - `http_api_curl`, on that request's handle:
 *   - pins the address the guard checked (`CURLOPT_RESOLVE`), so a DNS answer that changes after the check can't
 *     send it elsewhere, and turns off a proxy, which would resolve the name itself;
 *   - hands the response headers to `$onHead` as soon as they are complete, before the body;
 *   - hands each piece of the body to `$onBody` instead of keeping it in memory;
 *   - keeps the two deadlines, for the headers and for the whole exchange;
 *   - asks for no compression, so the body is the file's bytes and an offset into it can be resumed.
 *
 * Redirects aren't followed (`redirection` 0): the caller checks each hop with the guard. TLS is verified with
 * WordPress's CA bundle. Private and loopback hosts are allowed when the guard allows them (Decision D7), so the
 * request isn't made with `wp_safe_remote_get()`.
 */
final class WpHttpTransport implements HttpTransport
{
    public function get(
        ResolvedUrl $target,
        array $headers,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): TransportResult {
        if (! class_exists(Curl::class) || ! Curl::test(['ssl' => 'https' === $target->scheme])) {
            return new TransportResult(TransportResult::FAILED, 'fetching needs the PHP extension curl');
        }
        $state = new TransferState();
        $sent = [];
        foreach ($headers as $name => $value) {
            // The store refuses line breaks in both; dropping them here keeps any that got past it out of the request.
            $name = str_replace(["\r", "\n"], '', (string) $name);
            $sent[$name] = str_replace(["\r", "\n"], '', $value);
        }
        $version = defined('FLUX_IMPORTER_VERSION') ? FLUX_IMPORTER_VERSION : '0';
        $now = microtime(true);
        $transport = new Curl();

        $useCurl = static function (&$url, &$headers, &$data, &$type, &$options) use ($target, $transport): void {
            unset($headers, $data, $type);
            if ($url === $target->url) {
                $options['transport'] = $transport;
            }
        };
        $onHandle = static function (
            $handle,
            array $args,
            string $url
        ) use (
            $target,
            $transport,
            $state,
            $headersDeadline,
            $deadline,
            $onHead,
            $onBody,
        ): void {
            if ($state->handled || $url !== $target->url || ! $handle instanceof CurlHandle) {
                return;
            }
            unset($args);
            $state->handled = true;
            self::configure($handle, $target, $transport, $state, $headersDeadline, $deadline, $onHead, $onBody);
        };

        add_action('requests-requests.before_request', $useCurl, 10, 5);
        add_action('http_api_curl', $onHandle, PHP_INT_MAX, 3);
        try {
            $response = wp_remote_get($target->url, [
                'headers'     => $sent,
                'user-agent'  => 'FluxImporter/' . $version,
                'redirection' => 0,
                'httpversion' => '1.1',
                'sslverify'   => true,
                'decompress'  => false,
                // A backstop: the progress callback keeps both deadlines to the second.
                'timeout'     => max(1.0, $deadline - $now + 2.0),
            ]);
        } finally {
            remove_action('requests-requests.before_request', $useCurl, 10);
            remove_action('http_api_curl', $onHandle, PHP_INT_MAX);
        }

        if ($state->stopped) {
            return new TransportResult(TransportResult::STOPPED);
        }
        if ($state->headLate) {
            return new TransportResult(TransportResult::HEADERS_TIMEOUT);
        }
        if ($state->late) {
            return new TransportResult(TransportResult::DEADLINE);
        }
        if ($response instanceof WP_Error) {
            $message = $response->get_error_message();
            if (str_contains($message, 'cURL error 28')) {
                return new TransportResult($state->head ? TransportResult::DEADLINE : TransportResult::HEADERS_TIMEOUT);
            }

            return new TransportResult(TransportResult::FAILED, $message);
        }
        if (! $state->handled) {
            // Answered without this request reaching cURL, by a `pre_http_request` filter: its answer is handed over.
            return self::handOver($response, $onHead, $onBody);
        }

        return new TransportResult(TransportResult::COMPLETE);
    }

    /**
     * Sets the fetch's options on the API's cURL handle for this request.
     *
     * @param Closure(int, array<string, string>): bool $onHead
     * @param Closure(string): bool                     $onBody
     */
    private static function configure(
        CurlHandle $handle,
        ResolvedUrl $target,
        Curl $transport,
        TransferState $state,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): void {
        $now = microtime(true);
        $options = [
            CURLOPT_PROXY             => '',
            CURLOPT_NOPROXY           => '*',
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_ENCODING          => null,
            CURLOPT_NOSIGNAL          => true,
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) ceil(($headersDeadline - $now) * 1000)),
            CURLOPT_TIMEOUT_MS        => max(1, (int) ceil(($deadline - $now) * 1000) + 2000),
            CURLOPT_NOPROGRESS        => false,
            // A stop asked by `$onHead` or `$onBody` aborts the transfer here, never as a write error, which the
            // API's transport would answer by sending the request again.
            CURLOPT_PROGRESSFUNCTION  => static function () use ($state, $headersDeadline, $deadline): int {
                if ($state->stopped) {
                    return 1;
                }
                $at = microtime(true);
                if (! $state->head && $at > $headersDeadline) {
                    $state->headLate = true;
                    return 1;
                }
                if ($at > $deadline) {
                    $state->late = true;
                    return 1;
                }
                return 0;
            },
            CURLOPT_HEADERFUNCTION    => static function ($ch, string $line) use ($transport, $state, $onHead): int {
                self::header($line, $state, $onHead);

                // The API's transport still reads the headers, to build its response.
                return $transport->stream_headers($ch, $line);
            },
            CURLOPT_WRITEFUNCTION     => static function ($ch, string $chunk) use ($state, $onBody): int {
                unset($ch);
                if (! $state->stopped && ! $onBody($chunk)) {
                    $state->stopped = true;
                }

                return strlen($chunk);
            },
        ];
        if (1 !== preg_match('/^[\d.]+$|:/', $target->host)) {
            $options[CURLOPT_RESOLVE] = [$target->curlResolve()];
        }
        curl_setopt_array($handle, $options);
    }

    /**
     * Reads one header line; once the final response's headers are complete, asks `$onHead` whether to read the body.
     *
     * @param Closure(int, array<string, string>): bool $onHead
     */
    private static function header(string $line, TransferState $state, Closure $onHead): void
    {
        if ($state->stopped) {
            return;
        }
        if (1 === preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
            $state->status = (int) $m[1];
            $state->headers = [];
            return;
        }
        $trimmed = rtrim($line, "\r\n");
        if ('' === $trimmed) {
            if ($state->status < 200) {
                return;
            }
            $state->head = true;
            if (! $onHead($state->status, $state->headers)) {
                $state->stopped = true;
            }
            return;
        }
        $colon = strpos($trimmed, ':');
        if (false !== $colon) {
            $name = strtolower(trim(substr($trimmed, 0, $colon)));
            $value = trim(substr($trimmed, $colon + 1));
            $state->headers[$name] = isset($state->headers[$name]) ? $state->headers[$name] . ', ' . $value : $value;
        }
    }

    /**
     * A response a `pre_http_request` filter gave: its status and headers to `$onHead`, then its body to `$onBody`.
     *
     * @param array<string, mixed>                      $response
     * @param Closure(int, array<string, string>): bool $onHead
     * @param Closure(string): bool                     $onBody
     */
    private static function handOver(array $response, Closure $onHead, Closure $onBody): TransportResult
    {
        $headers = [];
        foreach ((array) wp_remote_retrieve_headers($response) as $name => $value) {
            $headers[strtolower((string) $name)] = is_array($value) ? implode(', ', $value) : (string) $value;
        }
        if (! $onHead((int) wp_remote_retrieve_response_code($response), $headers)) {
            return new TransportResult(TransportResult::STOPPED);
        }
        $body = wp_remote_retrieve_body($response);
        if ('' !== $body && ! $onBody($body)) {
            return new TransportResult(TransportResult::STOPPED);
        }

        return new TransportResult(TransportResult::COMPLETE);
    }
}
