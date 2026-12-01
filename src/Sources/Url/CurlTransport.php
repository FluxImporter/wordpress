<?php

declare(strict_types=1);

namespace FluxImporter\Sources\Url;

use Closure;
use CurlHandle;
use FluxImporter\Security\ResolvedUrl;

// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_errno, WordPress.WP.AlternativeFunctions.curl_curl_error
// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_close

/**
 * One GET through cURL (spec U10, U12). The WordPress HTTP API can't pin an address, stream a body to disk, judge
 * the headers before the body, nor keep a deadline for the headers apart from the whole, so this calls cURL itself.
 *
 * - The address is pinned with `CURLOPT_RESOLVE`; proxies from the environment are off, since a proxy would resolve
 *   the name itself.
 * - Redirects aren't followed: the caller checks each hop with the guard.
 * - No `Accept-Encoding` is sent, so the body is the file's bytes and its offsets can be resumed.
 * - TLS is verified, with WordPress's CA bundle when there is one.
 */
final class CurlTransport implements HttpTransport
{
    public function get(
        ResolvedUrl $target,
        array $headers,
        float $headersDeadline,
        float $deadline,
        Closure $onHead,
        Closure $onBody
    ): TransportResult {
        if (! function_exists('curl_init')) {
            return new TransportResult(TransportResult::FAILED, 'fetching needs the PHP extension curl');
        }
        $handle = curl_init();
        if (! $handle instanceof CurlHandle) {
            return new TransportResult(TransportResult::FAILED, 'cURL could not start');
        }
        $state = (object) [
            'status'   => 0,
            'headers'  => [],
            'head'     => false,
            'stopped'  => false,
            'headLate' => false,
            'late'     => false,
        ];
        $now = microtime(true);
        $lines = [];
        foreach ($headers as $name => $value) {
            // The store refuses line breaks in both; dropping them here keeps any that got past it out of the request.
            $lines[] = str_replace(["\r", "\n"], '', (string) $name) . ': ' . str_replace(["\r", "\n"], '', $value);
        }
        $version = defined('FLUX_IMPORTER_VERSION') ? FLUX_IMPORTER_VERSION : '0';
        $options = [
            CURLOPT_URL               => $target->url,
            CURLOPT_HTTPGET           => true,
            CURLOPT_HTTPHEADER        => $lines,
            CURLOPT_FOLLOWLOCATION    => false,
            CURLOPT_PROTOCOLS         => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_PROXY             => '',
            CURLOPT_NOPROXY           => '*',
            CURLOPT_NOSIGNAL          => true,
            CURLOPT_SSL_VERIFYPEER    => true,
            CURLOPT_SSL_VERIFYHOST    => 2,
            CURLOPT_USERAGENT         => 'FluxImporter/' . $version,
            CURLOPT_CONNECTTIMEOUT_MS => max(1, (int) ceil(($headersDeadline - $now) * 1000)),
            // A backstop: the progress callback below keeps both deadlines to the second.
            CURLOPT_TIMEOUT_MS        => max(1, (int) ceil(($deadline - $now) * 1000) + 2000),
            CURLOPT_NOPROGRESS        => false,
            CURLOPT_PROGRESSFUNCTION  => static function () use ($state, $headersDeadline, $deadline): int {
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
            CURLOPT_HEADERFUNCTION    => static function ($ch, string $line) use ($state, $onHead): int {
                unset($ch);
                $length = strlen($line);
                if (1 === preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m)) {
                    $state->status = (int) $m[1];
                    $state->headers = [];
                    return $length;
                }
                $trimmed = rtrim($line, "\r\n");
                if ('' === $trimmed) {
                    if ($state->status < 200) {
                        return $length;
                    }
                    $state->head = true;
                    if (! $onHead($state->status, $state->headers)) {
                        $state->stopped = true;
                        return 0;
                    }
                    return $length;
                }
                $colon = strpos($trimmed, ':');
                if (false !== $colon) {
                    $name = strtolower(trim(substr($trimmed, 0, $colon)));
                    $value = trim(substr($trimmed, $colon + 1));
                    $state->headers[$name] = isset($state->headers[$name])
                        ? $state->headers[$name] . ', ' . $value
                        : $value;
                }
                return $length;
            },
            CURLOPT_WRITEFUNCTION     => static function ($ch, string $chunk) use ($state, $onBody): int {
                unset($ch);
                if (! $onBody($chunk)) {
                    $state->stopped = true;
                    return 0;
                }
                return strlen($chunk);
            },
        ];
        if (1 !== preg_match('/^[\d.]+$|:/', $target->host)) {
            $options[CURLOPT_RESOLVE] = [$target->curlResolve()];
        }
        $bundle = defined('ABSPATH') && defined('WPINC') ? ABSPATH . WPINC . '/certificates/ca-bundle.crt' : '';
        if ('' !== $bundle && is_readable($bundle)) {
            $options[CURLOPT_CAINFO] = $bundle;
        }
        curl_setopt_array($handle, $options);
        curl_exec($handle);
        $errno = curl_errno($handle);
        $error = curl_error($handle);
        curl_close($handle);

        if ($state->stopped) {
            return new TransportResult(TransportResult::STOPPED);
        }
        if ($state->headLate) {
            return new TransportResult(TransportResult::HEADERS_TIMEOUT);
        }
        if ($state->late) {
            return new TransportResult(TransportResult::DEADLINE);
        }
        if (0 === $errno) {
            return new TransportResult(TransportResult::COMPLETE);
        }
        if (CURLE_OPERATION_TIMEDOUT === $errno) {
            return new TransportResult($state->head ? TransportResult::DEADLINE : TransportResult::HEADERS_TIMEOUT);
        }

        return new TransportResult(TransportResult::FAILED, $error);
    }
}
