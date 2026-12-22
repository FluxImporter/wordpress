<?php

declare(strict_types=1);

namespace FluxImporter\Tests\Support;

use RuntimeException;

/**
 * PHP's built-in web server on 127.0.0.1 and a free port, answering every request with `$body` (and `$headers`).
 * For the tests that need a real socket: cURL's pinning, and the transport's deadlines.
 */
final class LocalHttpServer
{
    /** @var resource */
    private $process;

    private function __construct(public readonly int $port, private readonly string $dir, $process)
    {
        $this->process = $process;
    }

    /**
     * @param array<string, string> $headers
     * @param int                   $delayMs Milliseconds before the answer.
     * @param int                   $dripMs  Milliseconds between body bytes; 0 sends the body at once.
     * @param array{string, string}|null $required A header name and value without which the answer is Relay's 401.
     */
    public static function start(
        string $body,
        array $headers = [],
        int $delayMs = 0,
        int $dripMs = 0,
        ?array $required = null
    ): self {
        $dir = sys_get_temp_dir() . '/flux-http-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/body', $body);
        $check = null === $required ? '' : sprintf(
            'if (%s !== ($_SERVER[%s] ?? null)) { http_response_code(401); header("Content-Type: application/json"); '
            . 'echo json_encode(["error" => ["code" => "UNAUTHORIZED", "message" => "Missing or wrong token"]]); '
            . 'return true; } ',
            var_export($required[1], true),
            var_export('HTTP_' . strtoupper(str_replace('-', '_', $required[0])), true),
        );
        file_put_contents($dir . '/router.php', '<?php ' . sprintf(
            'file_put_contents(%s, ".", FILE_APPEND); ',
            var_export($dir . '/hits', true),
        ) . $check . sprintf(
            'usleep(%d); foreach (%s as $n => $v) { header($n . ": " . $v); } '
            . '$b = file_get_contents(%s); if (0 === %d) { echo $b; return true; } '
            . 'header("Content-Length: " . strlen($b)); while (ob_get_level() > 0) { ob_end_flush(); } '
            . 'ob_implicit_flush(true); foreach (str_split($b) as $c) { echo $c; flush(); usleep(%d); } '
            . 'return true;',
            $delayMs * 1000,
            var_export($headers, true),
            var_export($dir . '/body', true),
            $dripMs,
            $dripMs * 1000,
        ));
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
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline) {
            $probe = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
            if (false !== $probe) {
                fclose($probe);
                return new self($port, $dir, $process);
            }
            usleep(20_000);
        }
        proc_terminate($process);
        throw new RuntimeException('The server did not start');
    }

    /**
     * A paged feed: the request with `?<param>=N` gets `$pages[N]`, any other page `$empty` (WordPress Task 28).
     *
     * @param array<int, string>    $pages
     * @param array<string, string> $headers
     */
    public static function pages(
        array $pages,
        string $empty,
        array $headers = ['Content-Type' => 'application/json'],
        string $param = 'page'
    ): self {
        $server = self::start('', $headers);
        foreach ($pages as $n => $body) {
            file_put_contents($server->dir . '/page-' . $n, $body);
        }
        file_put_contents($server->dir . '/router.php', '<?php ' . sprintf(
            'foreach (%s as $n => $v) { header($n . ": " . $v); } '
            . '$f = %s . "/page-" . (int) ($_GET[%s] ?? 0); echo is_file($f) ? file_get_contents($f) : %s; '
            . 'return true;',
            var_export($headers, true),
            var_export($server->dir, true),
            var_export($param, true),
            var_export($empty, true),
        ));

        return $server;
    }

    /**
     * A server that answers each request with what it got: the method, the `Content-Type` and the body, one per line
     * (`GuardedHttp`'s POSTs, Wave 3).
     */
    public static function echoing(): self
    {
        $server = self::start('');
        file_put_contents(
            $server->dir . '/router.php',
            '<?php header("Content-Type: text/plain"); echo $_SERVER["REQUEST_METHOD"], "\n", '
            . '$_SERVER["CONTENT_TYPE"] ?? "", "\n", file_get_contents("php://input"); return true;',
        );

        return $server;
    }

    /**
     * Serves `$body` from the next request on.
     */
    public function serve(string $body): void
    {
        file_put_contents($this->dir . '/body', $body);
    }

    /**
     * How many requests the server has answered (`start()`'s server only).
     */
    public function hits(): int
    {
        clearstatcache(true, $this->dir . '/hits');

        return is_file($this->dir . '/hits') ? (int) filesize($this->dir . '/hits') : 0;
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
}
