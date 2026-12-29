<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use RuntimeException;

/**
 * PHP's built-in web server on 127.0.0.1 serving files by path, for the media tests: each route has its bytes, its
 * headers, its status and optionally an `ETag` that a matching `If-None-Match` answers with 304; a body is sent with
 * its `Content-Length`, or `chunked` without one. A route with `authorization` answers 401 to a request without that
 * exact `Authorization` header. Every request is logged, so a test can count what was downloaded.
 */
final class MediaServer
{
    /** @var resource */
    private $process;

    /**
     * @param resource $process
     */
    private function __construct(public readonly int $port, private readonly string $dir, $process)
    {
        $this->process = $process;
    }

    /**
     * @param array<string, array{body: string, headers?: array<string, string>, status?: int, etag?: string,
     *     chunked?: bool, authorization?: string}> $routes
     */
    public static function start(array $routes): self
    {
        $dir = sys_get_temp_dir() . '/flux-media-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/log', '');
        file_put_contents($dir . '/authorization', '');
        file_put_contents($dir . '/router.php', '<?php '
            . '$path = (string) parse_url($_SERVER["REQUEST_URI"], PHP_URL_PATH); '
            . 'file_put_contents(__DIR__ . "/log", $path . "\n", FILE_APPEND | LOCK_EX); '
            . 'file_put_contents(__DIR__ . "/authorization", json_encode([$path, getallheaders()["Authorization"] ?? null]) . "\n", FILE_APPEND | LOCK_EX); '
            . '$routes = json_decode((string) file_get_contents(__DIR__ . "/routes.json"), true); '
            . '$route = $routes[$path] ?? null; '
            . 'if (null === $route) { http_response_code(404); echo "not found"; return true; } '
            . 'if (isset($route["authorization"]) && (getallheaders()["Authorization"] ?? null) !== $route["authorization"]) { '
            . 'http_response_code(401); return true; } '
            . 'if (isset($route["etag"]) && ($_SERVER["HTTP_IF_NONE_MATCH"] ?? null) === $route["etag"]) { '
            . 'http_response_code(304); return true; } '
            . 'http_response_code($route["status"] ?? 200); '
            . 'foreach ($route["headers"] ?? [] as $n => $v) { header($n . ": " . $v); } '
            . 'if (isset($route["etag"])) { header("ETag: " . $route["etag"]); } '
            . '$body = base64_decode($route["body"]); '
            // A chunked route sends its body in two flushed halves, with no Content-Length.
            . 'if (! empty($route["chunked"])) { $half = intdiv(strlen($body), 2); echo substr($body, 0, $half); '
            . 'flush(); echo substr($body, $half); return true; } '
            . 'header("Content-Length: " . strlen($body)); echo $body; return true;');
        $server = null;
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        if (false === $socket) {
            throw new RuntimeException('No free port');
        }
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $dir . '/router.php'],
            [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $dir,
        );
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start the server');
        }
        $server = new self($port, $dir, $process);
        $server->routes($routes);
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (false !== $probe) {
                fclose($probe);
                return $server;
            }
            usleep(20_000);
        }
        $server->stop();
        throw new RuntimeException('The server did not start');
    }

    /**
     * Replaces the routes from the next request on.
     *
     * @param array<string, array{body: string, headers?: array<string, string>, status?: int, etag?: string,
     *     chunked?: bool, authorization?: string}> $routes
     */
    public function routes(array $routes): void
    {
        $encoded = [];
        foreach ($routes as $path => $route) {
            $encoded[$path] = ['body' => base64_encode($route['body'])] + $route;
        }
        file_put_contents($this->dir . '/routes.json', (string) json_encode($encoded));
    }

    public function url(string $path): string
    {
        return 'http://127.0.0.1:' . $this->port . $path;
    }

    /**
     * How many requests asked for `$path` (every path when null).
     */
    public function hits(?string $path = null): int
    {
        $lines = array_filter(explode("\n", (string) file_get_contents($this->dir . '/log')));

        return count(null === $path ? $lines : array_filter($lines, static fn (string $l): bool => $l === $path));
    }

    /**
     * The `Authorization` header each request for `$path` carried (null for none), in order.
     *
     * @return list<?string>
     */
    public function authorizations(string $path): array
    {
        $out = [];
        foreach (array_filter(explode("\n", (string) file_get_contents($this->dir . '/authorization'))) as $line) {
            $entry = json_decode($line, true);
            if (is_array($entry) && $entry[0] === $path) {
                $out[] = is_string($entry[1]) ? $entry[1] : null;
            }
        }

        return $out;
    }

    public function stop(): void
    {
        proc_terminate($this->process);
        proc_close($this->process);
        foreach (glob($this->dir . '/*') ?: [] as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    /**
     * A 1×1 PNG of one colour: different colours give different bytes.
     */
    public static function png(int $red, int $green, int $blue): string
    {
        $chunk = static function (string $type, string $data): string {
            return pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
        };
        $header = pack('NNCCCCC', 1, 1, 8, 2, 0, 0, 0);
        $pixels = (string) gzcompress("\x00" . chr($red) . chr($green) . chr($blue));

        return "\x89PNG\r\n\x1a\n" . $chunk('IHDR', $header) . $chunk('IDAT', $pixels) . $chunk('IEND', '');
    }
}
