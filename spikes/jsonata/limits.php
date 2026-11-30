<?php
/**
 * Probes what jhumanj/jsonata-php does with runaway expressions: it has no step, depth or time
 * limit of its own, so the plugin would have to add them (PHP time limit, memory_limit, an AST
 * walk that rejects what the TypeScript engine rejects).
 *
 *   php limits.php          run every probe, each in its own process (a memory fatal cannot be caught)
 */

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

$probes = [
    'tail recursion, 10M steps' => '($f := function($n, $a) { $n > 0 ? $f($n - 1, $a + 1) : $a }; $f(10000000, 0))',
    'non-tail recursion, depth 100k' => '($f := function($n) { $n > 0 ? 1 + $f($n - 1) : 0 }; $f(100000))',
    'range of 5M' => '$count([1..5000000])',
    'range of 40k (the EmDash limit)' => '$count([1..40000])',
    '$pad 100M' => '$length($pad("a", 100000000))',
    'quadratic map over 3k x 3k' => '$count($map([1..3000], function($a) { $map([1..3000], function($b) { $a * $b }) }))',
];
$names = array_keys($probes);

if (!isset($argv[1])) {
    foreach (array_keys($names) as $i) {
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . $i . ' 2>/dev/null || echo "  (process died: memory limit or fatal)"');
    }
    passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' rate');
    exit;
}

$svc = new JsonataPhp\ExpressionService();

if ($argv[1] === 'rate') {
    // Throughput on a typical template expression, parse and evaluate every time.
    $expr = '$lowercase($replace(title, " ", "-")) & "-" & $round($number(price) * 1.2, 2)';
    $input = ['title' => 'Hello Big World', 'price' => '10.555'];
    $t = microtime(true);
    for ($i = 0; $i < 5000; $i++) {
        $svc->evaluate($expr, $input);
    }
    $ms = (microtime(true) - $t) * 1000;
    printf("typical expression, parse+eval x5000: %.0f ms (%.3f ms each)\n", $ms, $ms / 5000);
    exit;
}

pcntl_async_signals(true);
pcntl_signal(SIGALRM, static function (): void {
    throw new RuntimeException('TIMEOUT after 5 s');
});
ini_set('memory_limit', '256M');

$name = $names[(int) $argv[1]];
$t = microtime(true);
pcntl_alarm(5);
try {
    $out = 'ok ' . substr(json_encode($svc->evaluate($probes[$name], [])), 0, 40);
} catch (Throwable $e) {
    $out = get_class($e) . ': ' . substr($e->getMessage(), 0, 90);
}
pcntl_alarm(0);
printf("%-34s %6.0f ms  %s\n", $name, (microtime(true) - $t) * 1000, $out);
