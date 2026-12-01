# Parity slice 4 — schedules: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`), Task 7,
its Decision P5 (steps), Review Focus 4 (two ticks start one job), the Global Constraints; the site page
`emdash/guides/schedules.mdx` (fluximporter-site `main`); EmDash `plugin/schedules.ts`, `plugin/scheduler.ts`,
`plugin/cron-syntax.ts`, `plugin/launch.ts`, `plugin/pump.ts` and `admin/home/schedules/*` (emdash `9e03754`); the M6b
design `docs/superpowers/specs/2026-11-17-flux-import-m6b-scheduled-imports-design.md` (emdash); the shared fixture
`docs/shared/fixtures/cron-cases.json` (emdash PR #97). Controller Ruling 20 (a shorter step for web requests) and the
carries into Task 7: the New schedule button (Task 14 review), "Tomorrow" in the When label (Task 14 review, Minor 9),
the sweep of abandoned part files (Task 6 report, concern 2).
Predecessor: parity slice 3 (WordPress `2742810`)

---

## 1. What this slice delivers

A **schedule** runs a saved template on a saved source on a timetable written in EmDash's cron syntax, in UTC. WP-Cron
ticks every 5 minutes; each tick marks the schedules whose time has come as due, then does at most one step budget of
work: a launch's fetch steps, then its job's chunks. A real cron can call an authenticated endpoint instead of waiting
for page loads.

- REST (`flux-importer/v1`): `schedules` (list, create), `schedules/{id}` (get, update, delete), `schedules/{id}/run`
  (Run now), `cron` (the real-cron endpoint, its own token), `cron/token` (create, check, revoke the token).
- WP-CLI: `wp flux-importer cron-token [--revoke]` prints a new token once, or revokes it.
- WP-Cron: the hook `flux_importer_tick`, a recurring event every 5 minutes (`flux_importer_five_minutes`), and a single
  event 10 seconds later while work is left.
- Admin: the Schedules tab gets its table (name, template and source, when it runs and its next run, last run, Active,
  and Run now, Edit and Delete), the **New schedule** button and its dialog, which mirrors EmDash's `ScheduleDialog`.
- A deleted source a schedule uses is refused with `source_in_use` (EmDash Ruling 10). Templates have no delete route
  yet; Task 8 adds the same check.
- Fetches started from a web request yield after 25 s when the server can resume (Ruling 20, §2 C15).
- The tick deletes part files that abandoned fetches left (§2 C16).

Out of this slice: the run log (Task 17), missing entries (Task 11), `minRecords` (Task 26), `notify` (Task 27), the
push trigger (Task 29), a batch size per schedule (Task 9's jobs), rollback pauses (Task 10).

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| C1 | **The schedule row** is EmDash's `ScheduleRow` (`plugin/schedules.ts:71-110`) without what later slices add: `id`, `name` (1-100 characters, NFC, unique as written), `templateId`, `templateRevision`, `sourceId`, `sourcePin`, `cron`, `publish`, `enabled`, `pause` (`{reason, at, jobId?}`), `due` (`{at, force?}`), `current` (the launch in flight: `{claimedAt, phase: fetch\|job, jobId?, force?}`), `lastLaunch` (`{at, outcome, jobId?, errorCode?}`), `launchFailures`, `armedBy`, `revision`, `createdAt`, `updatedAt`, `createdBy`, `updatedBy`, and `nextRunAt` in the view (null while disabled). WordPress adds `lastImport` (C8). User fields are WordPress user IDs. `lastLaunch.outcome` and `pause.reason` are open sets of codes, as EmDash's are: Task 26 adds `too_few_records`, and the admin reads an unknown one as "for a reason this version does not know". Table `fluximporter_schedules`, database version 8. | The tab, the REST answers and the agent tools read the same shape on both platforms. |
| C2 | **Two counters.** `revision` is the route revision (EmDash's): a route write checks it (`schedule_changed`, 409) and moves it on. `version` is the storage revision every write compares and moves on, so a tick's write never makes an admin's open dialog stale (`writeSchedule`, `plugin/schedules.ts:298-317`). | EmDash keeps them apart the same way (route `revision`, KV revision). |
| C3 | **Cron syntax** is `cron-syntax.ts`, ported as `CronSyntax::problem()`: five fields or `@hourly`, `@daily`, `@weekly`, `@monthly`, `@yearly`; at most `CRON_MAX_LENGTH` (256) characters, counted in UTF-16 code units as JavaScript counts them; JavaScript's `\s` as the whitespace; the same messages. A refused expression answers `invalid_cron` (400) with the problem and `CRON_RULE`. `CronSyntaxTest::test_matches_emdash_cases` runs every case of `cron-cases.json`. | A schedule saved on one platform runs on the other. |
| C4 | **Next runs** are croner's, as EmDash's `nextCronTime` computes them (`CronSyntax::next()`): UTC, whole minutes, strictly after the given time at second precision; a day of month and a day of week that are both restricted (neither exactly `*`) match either; `7` is Sunday; the aliases are croner's (`@weekly` is `0 0 * * 0`). The fixture pins 3 runs from 6 times for every accepted case. | No PHP library matches croner; the fixture holds this one to it. |
| C5 | **When a run starts.** The tick marks every enabled schedule whose `nextRunAt` has passed as due (an older mark stays), then moves `nextRunAt` to the next run after now. Runs missed while the site was idle start once, as on EmDash. With WP-Cron a run starts at the first tick after its time, up to 5 minutes late, and only when the site has traffic or a real cron calls `wp-cron.php` or the cron endpoint. A schedule whose launch or job is still in flight when it comes due is not marked; its last run reads "Skipped: an import from this source was still running." (`busy`), as EmDash's launch says when its own job is open. | EmDash marks due at its task's time and its pump launches (`launch.ts` `markDue`, `pump.ts`). |
| C6 | **A tick** (`Scheduler::tick()`): sweep part files (C16), mark due (C5), then work while the step budget lasts (`StepBudget::seconds()`, measured from the tick's start): a schedule with a launch in flight first (oldest claim), else the oldest due mark. One unit is a launch's start and first fetch step, one more fetch step, or one job chunk (`JobRunner::run`, which keeps to the same budget). When work is left (a launch in flight or a due mark), a single `flux_importer_tick` event is scheduled 10 s later with the argument `continue`: WordPress drops a single event within 10 minutes of another with the same hook and arguments, and the recurring event has none. The real-cron endpoint runs the same tick. | Brief ("How work advances"); P5. |
| C7 | **The lock** is one options row per schedule, `flux_importer_schedule_lock_<id>`, holding `<expiry>:<token>` with a 10-minute expiry. It is inserted with `INSERT IGNORE`, so of two requests exactly one inserts it: `add_option()` writes with `ON DUPLICATE KEY UPDATE`, which reports success to both racers when their values differ. An expired lock is deleted only if it still holds the expired value, then taken; a release deletes only its own value. The tick reads the row again once it holds the lock, so a second tick finds the launch claimed or done. | Brief ("Locking", Review Focus 4); `add_option()` is not atomic. |
| C8 | **Unchanged content is skipped.** When the fetch is complete, a launch without `force` whose staged file's SHA-256 and template (ID and revision) equal the schedule's `lastImport` creates no job: its last run reads "The feed had not changed, so nothing was imported." (`unchanged`). A job that starts records `lastImport`; a job that fails clears it, so the same content runs again. EmDash keeps `lastImport` on the source (`plugin/sources.ts:909-946`); here it lives on the schedule, because slice 3's `jobs` route reads a source's last fetch without fetching, and slice 4's migration only creates its own table. A wizard import of the same content does not make the schedule skip; Task 9 can move it to the source. | Brief ("An unchanged source is skipped, and `force` runs anyway"). |
| C9 | **Pins.** A schedule pins its template's revision and its source's URL and credential (`sourcePin`, the SHA-256 of `{url, credential}`, or of `{kind, config}` for a provider's source), as EmDash does (`sourcePinOf`). At launch, a template gone, changed, a source gone or changed pauses the schedule (`template_gone`, `template_changed`, `source_gone`, `source_changed`) before any fetch. Switching a schedule on takes the template's current revision and the source's current pin: "Switched on, it runs the template's current version." | The site guide's pause table; a change never reaches a running timetable unnoticed. |
| C10 | **Who a run acts as.** `armedBy` is the user who created the schedule, switched it on, or changed what it runs (template, source). At launch the scheduler checks that this user exists and has `manage_options`; otherwise the schedule pauses `creator_gone` ("the person who turned it on can no longer manage the site"), and its last run reads "Couldn't start" with `CREATOR_GONE`. Job creation and each chunk run under `wp_set_current_user(armedBy)`; the user before is restored after. | Brief ("Who a run acts as"); EmDash checks `import:execute` (`launch.ts` `checkPins`). |
| C11 | **Failed launches.** A launch error keeps its code only (`lastLaunch.errorCode`, `^[A-Z][A-Z0-9_]{0,63}$`, job errors in capitals, as EmDash's `errorCode`); its message goes to the PHP error log, never a secret. `SOURCE_NOT_FOUND`, `CREDENTIAL_MISSING`, `URL_BLOCKED`, `TOO_LARGE`, `INVALID_TEMPLATE`, `TEMPLATE_NOT_RUNNABLE`, `FILTER_REWRITE_NEEDED`, `UNSUPPORTED_FORMAT` and `INVALID_OPTIONS` pause at once (EmDash's `PAUSES`); any other code is transient and counts, and at `LAUNCH_FAILURES_TO_PAUSE` (3) in a row the schedule pauses `fetch_failed`. A launch that starts or finds the content unchanged sets the count back to 0. | Brief ("Repeated failures"); `launch.ts:33-71`. |
| C12 | **The job.** Until Task 9, a launch creates slice 1's job (`JobRunner::create`, the staged file, the schedule's `publish`, the source's delimiter) through `ScheduleJobs`, which Task 9 replaces with its runner. Its chunks run in later units until it ends: `completed` ends the launch; `failed` pauses `job_failed` and clears `lastImport`; `cancelled` pauses `cancelled`. Slice 1 runs one job per template, so `job_in_progress` is `busy`, not a failure. A job that disappears ends the launch. | Brief ("Interfaces"). |
| C13 | **Routes**, under `manage_options`: `GET schedules` (`{items, hasMore, total}`, Ruling 9); `POST schedules` (201 `{schedule}`); `GET schedules/{id}`; `PATCH schedules/{id}` with `revision`; `DELETE schedules/{id}` with `revision`; `POST schedules/{id}/run` with an optional `force` (a due mark and a tick in 0 s; never a fetch in the request). A site holds at most 20 schedules (`schedule_limit`, 409). Create checks, before any write: the name (`invalid_name` 400, `name_taken` 409), the limit, the template (`template_not_found` 404, `template_changed` 409, `template_problems` 409 with the problems when it is invalid or doesn't fit the site), the source (`source_not_found` 404), the cron (`invalid_cron` 400), `publish` (`invalid_options` 400). An update with another `revision` is `schedule_changed` (409); changing the template or source, or deleting, while a launch is in flight is `schedule_busy` (409); Run now on a paused schedule is `schedule_disabled` (409). | EmDash's routes (`plugin/schedules.ts:606-805`), with WordPress's lower-case codes. |
| C14 | **The real-cron endpoint.** `POST flux-importer/v1/cron` runs one tick and answers `{more}`. It is open to any caller (`permission_callback` `__return_true`) and checks the header `X-Flux-Cron-Token` itself: the token is 32 random bytes (64 hex characters), shown once when made (`POST cron/token`, or `wp flux-importer cron-token`), stored as its SHA-256 in the option `flux_importer_cron_token` (not autoloaded), and compared with `hash_equals`. A wrong token, no token, or no token set answer the same 401 `unauthorized`. `GET cron/token` says whether one is set; `DELETE cron/token` revokes it. The token is never logged. | Brief ("Interfaces"). |
| C15 | **Web steps (Ruling 20).** A fetch step started from a web request (the `sources/{id}/fetch` route, a WP-Cron tick, the cron endpoint) stops after **25 s** when the server can resume (`Accept-Ranges: bytes`, a strong `ETag`, a known length) and returns `more`; the next request resumes by `Range`. A server that can't resume keeps P5's step, up to 120 s where `set_time_limit()` allows, since stopping it early would only fail it (`TIMEOUT`). WP-CLI never yields. 25 s keeps a resumable step's request, with its 15 s header wait inside it, under nginx's default 60 s `fastcgi_read_timeout` and Cloudflare's 100 s with room for the request's own work; a WP-Cron tick yields too, because `ALTERNATE_WP_CRON` runs it inside a visitor's request. A step whose server can't resume can still outlast a proxy: the admin then sees a 504 or 524 while PHP finishes the step, and `wp flux-importer fetch` stays the way out (slice 3, U16). | Ruling 20: shorter where it costs nothing, the planned length where shortening would fail the fetch. |
| C16 | **Part files left by abandoned fetches** are deleted by the tick: a file in `uploads/flux-importer/parts/` older than **10 minutes** (twice the longest lease, a 120 s step plus 30 s grace, rounded up to the lock's expiry), unless a source's fetch state still names it, whatever its age. A fetch whose lease ran out names its part file until the next step resumes it, so the sweep never takes a file a fetch can still use. | Task 6 report, concern 2. |
| C17 | **The admin.** The Schedules tab shows a table (Schedule, Source, When, Last run, Active, Actions) once there is a schedule, and the empty state with its checklist otherwise. **New schedule** opens the dialog: Name; Template and Source (selects); When it runs (Hourly, Daily, Weekly, Custom, with "Times are in UTC."); the minute, the day and the time (UTC), or the cron expression; Imported entries (Publish them, Save them as drafts); Cancel and Create schedule. Without a template or a source it says "Save a template and add a source first." Edit opens it with the row and sends only what changed with `revision`; `schedule_changed` offers Reload. Active switches a schedule off and on; Run now queues a run; Delete asks first. Copy follows EmDash's messages, with WordPress words where they differ ("as WordPress runs schedules" and `manage_options` in place of EmDash's). | Carried from Task 14; EmDash `ScheduleDialog.tsx`, `SchedulesTab.tsx`. |
| C18 | **No "Tomorrow".** The When control offers Hourly, Daily, Weekly and Custom, as EmDash's dialog does: no one-off "Tomorrow" choice (cron syntax has no one-shot date, and EmDash refuses one). The `When` label keeps "Today" and "Yesterday" and writes any other day as its date, as EmDash's `whenLabel` does, so a next run tomorrow reads "Next: 2 Dec 06:00 UTC". The handoff's "Next: tomorrow 03:00" (`Schedules.dc.html:68`) is a mock-up; EmDash shipped without it. | Parity with EmDash's dialog and label; one way of writing dates in both admins. |
| C19 | **Activation, deactivation, uninstall.** The recurring event is scheduled on activation and, when it is missing, on `init`; deactivation removes every `flux_importer_tick` event (`wp_unschedule_hook`). Uninstall drops the table and deletes the token and the lock rows. | Task 24's checklist names the scheduled events and options. |

## 3. Limits

| Limit | WordPress | EmDash |
| --- | --- | --- |
| Schedules per site | 20 | 20 |
| Schedule name | 1-100 characters | 1-100 characters |
| Cron expression | 256 UTF-16 code units | 256 |
| Failed launches before pausing | 3 | 3 |
| Tick | every 5 minutes, then 10 s while work is left | EmDash's scheduler, then the pump every 10 s |
| Lock | 10 minutes | the claim's 10 minutes (`LAUNCH_CLAIM_STALE_MS`) |
| Web fetch step | 25 s when resumable, else P5's | no steps |
| Part file sweep | older than 10 minutes, and named by no fetch | none |

## 4. Differences that remain

- `lastImport` lives on the schedule (C8).
- A run starts up to 5 minutes after its time with WP-Cron alone (C5).
- No batch size, missing-entries choice, `minRecords`, run log or rollback pause yet (§1).
- The owner check is `manage_options`, not `import:execute` (C10).
- Error codes are lower case on routes, as every WordPress route answers; `lastLaunch.errorCode` is EmDash's capitals.

## 5. Review focus

1. **Two ticks at once** start one job and write each post once (Review Focus 4):
   `SchedulerTest::test_concurrent_ticks_start_one_job` runs two ticks in parallel PHP processes in wp-env.
2. **A tick never outlasts its budget by more than one unit**, and the work left goes on 10 s later:
   `test_continues_work_across_ticks_within_step_budget`.
3. **The token** is compared in constant time, stored hashed, shown once and never logged.
4. **The sweep** never deletes a part file a fetch still names: `StagedFilesTest`.
