# JSONata in PHP: spike findings

Question: how does the WordPress plugin (PHP 8.1, GPL) evaluate the same `expr` and `filter` JSONata expressions the EmDash plugin evaluates with the `jsonata` npm package (2.2.2), so one template gives the same result on both platforms?

## Recommendation

**Use `jhumanj/jsonata-php` (MIT), as a vendored fork under FluxImporter, wrapped in a policy and limits layer.** Do not write an in-house subset.

- It passes every expression in the EmDash template docs and unit tests (94 of 94 comparable cases) and 380 of 399 in a wider language set. None of the 19 differences is a documented template idiom, except the large-integer group and the empty-object result (`{}` comes back as an empty array).
- It runs on PHP 8.1.34 although its `composer.json` says `^8.2`: `composer.lock` here was generated with `composer install --ignore-platform-req=php`, and every case and probe in this folder ran on 8.1.34. Fork it, relax the constraint to `>=8.1`, and run its own upstream-fixture suite on 8.1 in CI.
- Effort (an estimate, not a measurement): about 5.5 working days (range 4 to 6). An in-house subset would be 10 to 15 days, with its own parser, evaluator and about 45 built-ins, and more room for parity bugs.
- Risks: a young single-maintainer package (v0.0.9, 8 open issues), hence the fork; and no resource limits of its own (below).

## Candidates

| Candidate | Version / last release | Licence | Pure PHP 8.1 | Open issues | Result |
| --- | --- | --- | --- | --- | --- |
| `jhumanj/jsonata-php` | v0.0.9, 2026-10-13 | MIT | Yes (`ext-json` only; declares `^8.2` but runs on 8.1.34) | 8 | 474 pass / 19 fail of 493 compared |
| `monster-anshu/jsonata-php` | 0.0.1, 2025-08-31 (single release, README says tests are "On Progress") | MIT (in `composer.json`, no licence file) | Yes | 0 | 162 pass / 331 fail: every `$function()` call returns null, so only paths and operators work. Rejected. |
| `o360-main/php-jsonata` | none on Packagist | MIT | No: wraps a downloaded native binary | n/a | Rejected |
| `georgeashraf/php-jsonata` | none, last push 2023-07 | none stated | Yes, about 500 lines | 0 | Rejected: a stub |

Searched Packagist (`jsonata`, `jsonata php`) and GitHub (`jsonata php`, `--language=php`). Running Node or QuickJS from PHP was not tried: shared hosting cannot be assumed to have it.

## Cases and results

`cases.json` holds 512 cases: the template docs (`template-format.md` "Expressions", the field example, the filter, the media guide), the EmDash unit tests (`packages/emdash/tests/unit/expressions.test.ts`) and a language set (paths, predicates, order-by, ranges, operators, coercions, number formatting, date functions, every allowed built-in with odd arguments, syntax errors). Each has the input record and the output the EmDash engine gave (`compileExpression` with its limits).

512 cases, 19 not compared, 493 compared. Of the 19: 18 are refused by the EmDash template policy, not by JSONata (`$sort`, `$now`, regexes, wildcards, `$toMillis` with a picture, indented `$string`, and so on), and 1 (`$replace('abc', 'b', nope)`) is a JavaScript TypeError inside the EmDash engine. The 18 are skipped because the PHP side needs the same refusals from its own policy layer, not from the library.

Comparison rules (`run.php`): a value must match as JSON, and an expected empty object `{}` is different from an empty array `[]` (`cases.json` is read twice, once with objects kept as `stdClass` for the expected value). An expected error passes only if the candidate throws a JSONata error that carries a code (S, T or D plus four digits); the harness timeout, a TypeError or any other PHP error is a failure. The code is then compared with the expected one and reported separately (1 mismatch among the passes: `a.` gives S0203, not S0207). Inputs reach the library as PHP arrays, because it does not accept `stdClass`.

| Group | Compared | `jhumanj` | `monster` |
| --- | --- | --- | --- |
| EmDash unit tests | 81 | 81 pass | 13 pass |
| Template docs | 13 | 13 pass | 5 pass |
| Language set | 399 | 380 pass, 19 fail | 144 pass |

## The 19 failures in `jhumanj`

| Case | EmDash (JS) | PHP | Importance |
| --- | --- | --- | --- |
| `$string(123456789012345678)`, `$string(100000000000000000000)`, `$string(1000000000000000000000)`, `$string(9007199254740993)`, `$string(123456789012345680000)` (5 cases) | doubles: `123456789012345680`, `1e+21` | int/float mixing: wrong digits or the int64 ceiling | Real. Integers above 2^53 must be read as floats. About half a day. |
| `$number('9007199254740993')` | `9007199254740992` | keeps the exact integer | Same fix. |
| `{}` and `{'a': nope}` | an empty object | an empty array `[]` | Real for JSON output: an empty object constructor must stay an object (the library also gives `$type({})` as `array` for an empty object input). Fix in the wrapper or fork; about half a day with the `{}` vs `[]` marker below. |
| `1 / 0` | no result | `0` | Minor. |
| `nope < 1` | `undefined` | `false` | Minor: a filter skips both. |
| `$toMillis('2024-02-30')` | rolls over to 2024-03-01 | throws D3110 | Edge; decide the contract. |
| `$toMillis('')` | throws D3110 | null | Edge. |
| `$fromMillis(..., '[H01]:[m01]', '-0530')` | `06:00` | `07:00` | jsonata-js quirk (see below); PHP is right. |
| `$number('-.5')` | throws D3030 | `-0.5` | Edge. |
| `$decodeUrlComponent('%zz')` | throws D3140 | returns the input | Edge. |
| `$encodeUrlComponent('\ud800')` | throws D3140 | empty string | Edge. |
| `items[0..1].tag` | S0202 syntax error | evaluates | jsonata-js quirk (see below); harmless. |
| `a..b` | S0201 syntax error | null | Edge: should fail at save time. |
| `[1,2,3].$count()` | T0410 | `[1,1,1]` | Edge. |

### Two jsonata-js quirks not to copy

- A negative timezone offset in `$fromMillis` (`'-0530'`) gives the wrong hour in jsonata-js; the PHP result is correct. The spec should say what is right, not copy the JS bug.
- `items[0..1]` is a syntax error in jsonata-js 2.2.2 but a valid range in PHP. Accepting more is harmless.

## What the wrapper must add

Checked with `php limits.php` on PHP 8.1:

| Probe | Result |
| --- | --- |
| Runaway recursion (10M tail calls; 100k deep) | Stops with U1001 in under 0.2 s |
| `$count([1..40000])` | 12 ms |
| `$count([1..5000000])`, `$pad('a', 100000000)` | Process dies on the memory limit: no sequence or pad cap |
| 3000 x 3000 nested `$map` | Runs past 5 s: no step or time limit |
| Typical expression, parse and evaluate | 0.2 ms |

1. **Policy walk** over the library's public AST, mirroring `compileExpression`: the same allowed functions, the same refusals (regexes, `|...|`, `*`/`**`, `expr{...}`, `@`/`#`, built-ins passed as values, `$now`/`$random`/`$shuffle`, the 4,096-byte limit). The "policy" cases in `cases.json` become its tests.
2. **Limits mirroring EmDash's:** 100,000 steps, sequences of 100,000, depth 200, `$pad` width 10,000, array nesting 32, capped `$fromMillis` pictures, plus `set_time_limit` and a memory guard per record.
3. **Big-integer handling:** read integers above 2^53 as floats and format them as JS does.
4. **null vs undefined:** the library returns null for both; mark undefined with a sentinel.
5. **`{}` vs `[]`:** `json_decode(..., true)` loses the difference, and the library gives `[]` for an empty object result (cases `{}` and `{'a': nope}`); keep a marker for objects.
6. Fix or document the 19 differences above (a day or less).

## Effort

| Step | Estimate |
| --- | --- |
| Fork, relax to PHP `>=8.1`, run its upstream suite on 8.1 in CI | 0.5 day |
| Policy walk, tested from `cases.json` | 1.5 days |
| Limits | 1.5 days |
| Numbers, undefined, `{}` vs `[]`, listed fixes | 1 day |
| Wire into the importer; run the shared `cases.json` in both repos' CI | 1 day |
| **Total** | **about 5.5 days (4 to 6), estimates** |

In-house subset for comparison: lexer, Pratt parser, evaluator and the 45 allowed built-ins including `$toMillis`/`$fromMillis` pictures: 10 to 15 days, with every date, number-format and coercion rule needing its own parity case.

## Reproduce

```
cd spikes/jsonata
composer install --ignore-platform-req=php   # jhumanj says ^8.2; it runs on 8.1
php run.php --list                           # both candidates, failures printed
php limits.php                               # runaway and throughput probes
```

`cases.json` was generated by evaluating each expression through the EmDash engine's `packages/emdash/src/engine/expressions.ts` with a small Node script kept outside this repo. Regenerate it when the EmDash template docs or engine change.
