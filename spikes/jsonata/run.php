<?php
/**
 * Runs every case in cases.json through each candidate PHP JSONata library and compares the
 * result with what the EmDash engine (jsonata 2.2.2 on Node) gave.
 *
 *   php run.php [candidate ...]        candidates: jhumanj, monster
 *   php run.php --list jhumanj         print every failing case in detail
 *
 * Writes results/<candidate>.json. Pass/fail rules:
 *   ok        -> the candidate returns the same value (numbers compared as JSON numbers)
 *   undefined -> the candidate returns null/undefined (PHP cannot tell them apart; see FINDINGS)
 *   error     -> the candidate throws (the JSONata code is compared too and reported separately)
 *   error     -> (above) a throw passes only if it carries a JSONata code (S/T/D + 4 digits) and is not
 *                the harness TIMEOUT
 *   {} vs []  -> an expected empty object and an empty array are different results
 *   policy    -> cases the EmDash engine refuses for its own reasons (a template policy, not a
 *                JSONata behaviour); skipped
 */

declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

ini_set('serialize_precision', '-1');
ini_set('memory_limit', '512M');

$args = array_slice($argv, 1);
$list = false;
if ($args && $args[0] === '--list') {
    $list = true;
    array_shift($args);
}
$candidates = $args ?: ['jhumanj', 'monster'];

/** @return callable(string, mixed): mixed */
function adapter(string $name): callable
{
    switch ($name) {
        case 'jhumanj':
            $svc = new JsonataPhp\ExpressionService();
            return static fn (string $expr, mixed $input): mixed => $svc->evaluate($expr, $input);
        case 'monster':
            return static function (string $expr, mixed $input): mixed {
                $j = new Monster\JsonataPhp\Jsonata($expr);
                return $j->evaluate($input);
            };
    }
    throw new InvalidArgumentException("unknown candidate $name");
}

/**
 * Integral floats to ints, so two results compare as JSON values. A candidate's result keeps PHP
 * arrays (an empty one encodes as []); the expected value keeps stdClass (an empty one encodes as
 * {}), so an empty object and an empty array compare as different.
 */
function norm(mixed $v): mixed
{
    if ($v instanceof Traversable) {
        $v = iterator_to_array($v);
    }
    if ($v instanceof stdClass) {
        $o = new stdClass();
        foreach (get_object_vars($v) as $k => $x) {
            $o->$k = norm($x);
        }
        return $o;
    }
    if (is_object($v)) {
        $v = get_object_vars($v);
    }
    if (is_array($v)) {
        return array_map('norm', $v);
    }
    if (is_float($v) && is_finite($v) && floor($v) === $v && abs($v) < 1e15) {
        return (int) $v;
    }
    return $v;
}

function errorCode(string $message): ?string
{
    return preg_match('/\b([STD]\d{4})\b/', $message, $m) ? $m[1] : null;
}

$raw = (string) file_get_contents(__DIR__ . '/cases.json');
$cases = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
// The same file with objects kept as stdClass, so expected values tell {} from [].
$caseObjects = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
@mkdir(__DIR__ . '/results');
pcntl_async_signals(true);
pcntl_signal(SIGALRM, static function (): void {
    throw new RuntimeException('TIMEOUT');
});

foreach ($candidates as $name) {
    $run = adapter($name);
    $rows = [];
    $tally = ['pass' => 0, 'fail' => 0, 'policy' => 0, 'engine_error' => 0, 'code_mismatch' => 0];
    foreach ($cases as $idx => $case) {
        $exp = $case['expected'];
        $expValue = $caseObjects[$idx]->expected->value ?? null;
        $isPolicy = ($exp['status'] === 'error' || $exp['status'] === 'compile_error')
            && !str_starts_with($exp['message'], 'JSONata ');
        if ($isPolicy) {
            // A JavaScript TypeError inside the EmDash engine is not a JSONata behaviour either.
            $kind = str_starts_with($exp['message'], 'Cannot read properties') ? 'engine_error' : 'policy';
            $rows[] = ['id' => $case['id'], 'result' => $kind];
            $tally[$kind]++;
            continue;
        }
        $got = null;
        $threw = null;
        pcntl_alarm(5);
        try {
            $got = norm($run($case['expr'], $case['input']));
        } catch (Throwable $e) {
            $threw = get_class($e) . ': ' . $e->getMessage();
        }
        pcntl_alarm(0);

        $row = ['id' => $case['id'], 'expr' => $case['expr']];
        if ($exp['status'] === 'ok' && !empty($exp['undefined'])) {
            $pass = $threw === null && $got === null;
        } elseif ($exp['status'] === 'ok') {
            $pass = $threw === null && json_encode($got) === json_encode(norm($expValue));
        } else {
            // A throw counts only if it is a JSONata error (it carries a code) and not the harness
            // timeout; a TypeError, a PHP error or a timeout is a failure.
            $pass = $threw !== null && !str_contains($threw, 'TIMEOUT') && errorCode($threw) !== null;
            if ($pass && errorCode($threw) !== errorCode($exp['message'])) {
                $row['code_mismatch'] = [errorCode($exp['message']), errorCode($threw)];
                $tally['code_mismatch']++;
            }
        }
        $row['result'] = $pass ? 'pass' : 'fail';
        if (!$pass) {
            $row['expected'] = $exp;
            $row['got'] = $threw !== null ? ['threw' => $threw] : ['value' => $got];
        }
        $tally[$pass ? 'pass' : 'fail']++;
        $rows[] = $row;
    }
    file_put_contents(
        __DIR__ . "/results/$name.json",
        json_encode(['candidate' => $name, 'tally' => $tally, 'cases' => $rows], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR) . "\n",
    );
    $compared = $tally['pass'] + $tally['fail'];
    printf(
        "%-8s pass %d / %d compared (%d policy + %d engine-error cases skipped; %d error-code mismatches among passes)\n",
        $name, $tally['pass'], $compared, $tally['policy'], $tally['engine_error'], $tally['code_mismatch'],
    );
    if ($list) {
        foreach ($rows as $r) {
            if ($r['result'] === 'fail') {
                echo '  ', $r['id'], '  ', $r['expr'], "\n     want ", json_encode($r['expected']['value'] ?? $r['expected']['message'] ?? 'undefined', JSON_UNESCAPED_UNICODE), "\n     got  ", json_encode($r['got'], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR), "\n";
            }
        }
    }
}
