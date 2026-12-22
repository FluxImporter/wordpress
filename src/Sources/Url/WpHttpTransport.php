<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Url;

use Closure;
use CurlHandle;
use FluxImporter\Security\ResolvedUrl;
use WP_Error;
use WpOrg\Requests\Transport\Curl;

/**
 * One request through the WordPress HTTP API (`wp_remote_request()`; spec U10, U12), so the site's own HTTP settings
 * and filters apply to it (`pre_http_request`, `http_request_args`, `WP_HTTP_BLOCK_EXTERNAL`, `http_api_debug`). What
 * the fetch needs on top, the API's own hooks add, for this request only (they are added before the call, check that
 * the request is this one, and are removed after it):
 *
 * - `requests-requests.before_request` makes the request use the API's cURL transport, so the address can be pinned,
 *   and bounds the connection by the headers' deadline (the API's `connect_timeout`);
 * - `pre_http_send_through_proxy` keeps the site's proxy out of it, since a proxy would resolve the name itself;
 * - `requests-request.progress`, the API's action for each piece of the body as it arrives, hands the response
 *   headers to `$onHead` before the first piece and each piece to `$onBody`, keeps the exchange's deadline, and ends
 *   the exchange when either asks to stop. The API keeps no copy of the body (`limit_response_size`);
 * - `http_api_curl` pins the address the guard checked (`CURLOPT_RESOLVE`), so a DNS answer that changes after the
 *   check can't send the request elsewhere, and turns off a proxy from the environment (`CURLOPT_NOPROXY`). These two
 *   options are the only cURL the plugin sets: the HTTP API offers no way to connect to a given address.
 *
 * The whole exchange is bounded by `timeout`. Redirects aren't followed (`redirection` 0): the caller checks each hop
 * with the guard. TLS is verified with WordPress's CA bundle. The body is asked for uncompressed, so the bytes counted
 * and resumed from are the file's. Private and loopback hosts are allowed when the guard allows them (Decision D7), so
 * the request isn't made with `wp_safe_remote_get()`.
 *
 * `get()` is the URL source's and the media fetch's GET. `request()` (`RequestTransport`) also sends a POST with a
 * body, for extensions through `GuardedHttp` (connectors.md §4.2): the same pin, hooks and deadlines, and still no
 * redirect followed. It takes the method as given: the caller sends only GET or POST, and a body only with POST.
 */
final class WpHttpTransport implements RequestTransport
{
    public function get(
        ResolvedUrl $target,
        array $headers,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): TransportResult {
        return $this->request('GET', $target, $headers, null, $headersDeadline, $deadline, $onHead, $onBody);
    }

    public function request(
        string $method,
        ResolvedUrl $target,
        array $headers,
        ?string $body,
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
        $named = array_map('strtolower', array_keys($sent));
        if (! in_array('accept-encoding', $named, true)) {
            $sent['Accept-Encoding'] = 'identity';
        }
        $version = defined('FLUX_IMPORTER_VERSION') ? FLUX_IMPORTER_VERSION : '0';
        $now = microtime(true);
        $transport = new Curl();

        $useCurl = static function (
            &$url,
            &$headers,
            &$data,
            &$type,
            &$options
        ) use (
            $target,
            $transport,
            $headersDeadline,
        ): void {
            unset($headers, $data, $type);
            if ($url === $target->url) {
                $options['transport'] = $transport;
                $options['connect_timeout'] = max(0.001, $headersDeadline - microtime(true));
            }
        };
        $noProxy = static fn ($send, string $uri) => $uri === $target->url ? false : $send;
        $pin = static function ($handle, array $args, string $url) use ($target, $state): void {
            unset($args);
            $state->handled = $url === $target->url && $handle instanceof CurlHandle;
            if (! $state->handled) {
                return;
            }
            $options = [CURLOPT_NOPROXY => '*'];
            if (1 !== preg_match('/^[\d.]+$|:/', $target->host)) {
                $options[CURLOPT_RESOLVE] = [$target->curlResolve()];
            }
            // The HTTP API's own handle, through its `http_api_curl` hook: the API has no way to pin an address.
            curl_setopt_array($handle, $options); // phpcs:ignore WordPress.WP.AlternativeFunctions
        };
        $sentDone = static function () use ($state): void {
            $state->handled = false;
        };
        $onProgress = static function ($chunk) use (
            $transport,
            $state,
            $headersDeadline,
            $deadline,
            $onHead,
            $onBody,
        ): void {
            if (! $state->handled) {
                return;
            }
            if (! $state->head) {
                $state->head = true;
                self::readHead((string) $transport->headers, $state);
                if (microtime(true) > $headersDeadline) {
                    $state->headLate = true;
                    throw new TransferStopped();
                }
                if (! $onHead($state->status, $state->headers)) {
                    $state->stopped = true;
                    throw new TransferStopped();
                }
            }
            if (microtime(true) > $deadline) {
                $state->late = true;
                throw new TransferStopped();
            }
            if (! $onBody((string) $chunk)) {
                $state->stopped = true;
                throw new TransferStopped();
            }
        };

        add_action('requests-requests.before_request', $useCurl, 10, 5);
        add_filter('pre_http_send_through_proxy', $noProxy, PHP_INT_MAX, 2);
        add_action('http_api_curl', $pin, PHP_INT_MAX, 3);
        add_action('requests-curl.after_send', $sentDone);
        add_action('requests-request.progress', $onProgress);
        try {
            $args = [
                'method'              => strtoupper($method),
                'headers'             => $sent,
                'user-agent'          => 'FluxImporter/' . $version,
                'redirection'         => 0,
                'httpversion'         => '1.1',
                'sslverify'           => true,
                'decompress'          => false,
                'timeout'             => max(0.001, $deadline - $now),
                // `$onBody` gets the body as it arrives (above); the API keeps no more than a byte of it.
                'limit_response_size' => 1,
            ];
            if (null !== $body) {
                $args['body'] = $body;
            }
            $response = wp_remote_request($target->url, $args);
        } catch (TransferStopped) {
            $response = null;
        } finally {
            remove_action('requests-requests.before_request', $useCurl, 10);
            remove_filter('pre_http_send_through_proxy', $noProxy, PHP_INT_MAX);
            remove_action('http_api_curl', $pin, PHP_INT_MAX);
            remove_action('requests-curl.after_send', $sentDone);
            remove_action('requests-request.progress', $onProgress);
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
        if (! is_array($response)) {
            return new TransportResult(TransportResult::FAILED, 'the request ended without an answer');
        }
        if (! $state->head) {
            // No body came through the API's progress action: an empty one, or an answer a `pre_http_request` filter
            // gave without the request leaving the site. Its head and body are handed over now.
            return self::handOver($response, $onHead, $onBody);
        }

        return new TransportResult(TransportResult::COMPLETE);
    }

    /**
     * The final response's status and headers from the raw header block the API's transport kept (the last block,
     * after any interim `100 Continue`), names lower-cased and repeated ones joined by ", ".
     */
    private static function readHead(string $raw, TransferState $state): void
    {
        $blocks = preg_split('/\r?\n\r?\n/', trim($raw));
        $last = is_array($blocks) ? (string) end($blocks) : '';
        foreach (preg_split('/\r?\n/', $last) ?: [] as $line) {
            if (1 === preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                $state->status = (int) $m[1];
                $state->headers = [];
                continue;
            }
            $colon = strpos($line, ':');
            if (false !== $colon) {
                $name = strtolower(trim(substr($line, 0, $colon)));
                $value = trim(substr($line, $colon + 1));
                $before = $state->headers[$name] ?? null;
                $state->headers[$name] = null === $before ? $value : $before . ', ' . $value;
            }
        }
    }

    /**
     * A response with no body read yet (an empty one, or one a `pre_http_request` filter gave): its status and headers
     * to `$onHead`, then its body, if any, to `$onBody`.
     *
     * @param array<string, mixed>                      $response
     * @param Closure(int, array<string, string>): bool $onHead
     * @param Closure(string): bool                     $onBody
     */
    private static function handOver(array $response, Closure $onHead, Closure $onBody): TransportResult
    {
        $headers = [];
        $all = wp_remote_retrieve_headers($response);
        // A real response's headers are the API's case-insensitive dictionary, which an `(array)` cast would empty.
        foreach (is_iterable($all) ? $all : [] as $name => $value) {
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
