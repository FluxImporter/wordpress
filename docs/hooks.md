# Hooks

Flux Importer fires three actions that other plugins and themes can build on. Their names and argument shapes are
stable from 1.0.0: a context key may be added in a later version, and none is removed.

| Hook | Fires |
| --- | --- |
| `flux_importer/record_written` | After a record creates or updates an entity, or a rollback restores one |
| `flux_importer/record_removed` | After a rollback moves to the Trash a post an import created, or deletes a user or term it created (on a network, takes the user off the site), and after an import's missing-entries phase moves a post to the Trash or unpublishes it |
| `flux_importer/job_finished` | Once each time a real import's or rollback's run ends |

The constants are on `FluxImporter\Jobs\Hooks`: `Hooks::RECORD_WRITTEN`, `Hooks::RECORD_REMOVED` and
`Hooks::JOB_FINISHED`.

Three more actions, and `Scheduler::markDueSoon()`, are for add-ons such as Flux Importer Pro: see
[Actions for add-ons](#actions-for-add-ons).

## What every listener must know

- **Dry runs fire nothing.** A dry run plans every record and writes nothing, so no hook runs. A dry rollback, which
  counts what a rollback would do, fires nothing either.
- **Delivery is at least once.** An import runs in steps. If PHP stops a step after a record was written and its hook
  ran, but before the record was marked done, the next step finishes that record (writing it again only if the first
  write didn't complete) and fires its hook again. Write listeners that are safe to run twice for the same record:
  check before you add, or overwrite instead of appending.
- **A listener that throws doesn't stop the import.** The record is kept as written and gets the warning
  `hook_failed` ("A listener of flux_importer/record_written failed: ..."), which the job's records show. A throwing
  `job_finished` listener is logged with `error_log()`.
- **Listeners run as the import's user.** A schedule's import runs as the person who turned the schedule on; WP-CLI
  runs as the user `--user` names.
- **A listener that saves the post reads as an editor.** `record_written` fires after the import notes what it wrote
  and when, and so does `record_removed` after the missing-entries phase unpublishes a post. A listener that then
  saves the post (`wp_update_post()`, for instance) moves its modified time, so the next run reads the post as saved
  by someone. A mapped value the listener changed is then an editor's change, written over at the next run unless
  `rules.protectEdited` keeps it, and with `rules.protectEdited` a field the import hasn't written yet counts as
  edited too. To keep data of your own on the post, use `update_post_meta()` on a key the template doesn't map: it
  doesn't save the post.

## `flux_importer/record_written`

```php
do_action( 'flux_importer/record_written', int $object_id, array $context );
```

Runs after each create or update, once the entity, its meta, its terms and its change fingerprints are written.
`$object_id` is the post, user or term id, as `$context['entity']` says.
An update writes only the fields that changed, so one that changes only meta or terms doesn't save the post, and
`save_post` doesn't run for it. Listen here to learn of every write.

| Key | Type | Value |
| --- | --- | --- |
| `entity` | `string` | `post`, `user` or `term` |
| `action` | `string` | `create`, `update`, or `restore` when a rollback put back the values the entity had before an import |
| `job_id` | `int` | The import job, or for `restore` the rollback job |
| `template_id` | `string` | The template the job ran |
| `schedule_id` | `?string` | The schedule that started the job (a UUID), or null |
| `owner` | `string` | The template's `owner`, or `''` |
| `key` | `?string` | The record's key value |
| `changes` | `list<array{field: string, before: mixed, after: mixed}>` | The fields the record changed; on a create, every field it set, with `before` null. A mapped `user_pass` is never passed: its `after` is the marker `"[set]"`, whatever type the template gives it |
| `rollback_of` | `int` | Only for `restore`: the import the rollback undoes |
| `parent_id` | `int` | Only for a child record (a template's `children`): the parent record's post, which the child's parent field links to. A child's `owner` is `''` and its `key` the child's own key |

A listener that saves the post itself (`wp_update_post()`, or a change to a field the template maps) moves its
modified time, so the post looks edited since the import: a later missing-entries phase then keeps it (`missing_edited`)
even when the feed no longer lists it, as it keeps any post someone changed. A template whose posts such a listener
saves never removes them. Write to meta of your own (as below) when you only need to note the import; that changes
neither.

A record the import finds unchanged writes nothing and fires nothing. A rollback fires `restore` for each entity it
gives its earlier values back to, including one it brings back from the Trash, after the values are written; an entity
it keeps because it changed since the import fires nothing.

```php
add_action( 'flux_importer/record_written', function ( int $id, array $context ): void {
	if ( 'post' !== $context['entity'] || 'my-courses' !== $context['owner'] ) {
		return;
	}
	// Idempotent: the same record may arrive twice.
	update_post_meta( $id, '_my_synced_at', time() );
}, 10, 2 );
```

## `flux_importer/record_removed`

```php
do_action( 'flux_importer/record_removed', int $object_id, array $context );
```

Runs after a rollback removes an entity the import created: a post goes to the Trash (`action` `trash`), where an
editor can still restore it, and a user or term is deleted (`delete`). With the Trash turned off (`EMPTY_TRASH_DAYS`
0), WordPress deletes the post for good, comments included, and the action says so: `delete`. Its context is
`record_written`'s, with `job_id` the rollback job and `rollback_of` the import, and `changes` empty.

On a multisite network a user account belongs to the whole network, so a site's rollback takes the user it created off
that site only and keeps the account (`action` `remove_from_site`); the rollback's row carries a `removed_from_site`
warning. A later import on that site whose record has the same key, under a template with the same owner, adds the
user back to the site with the mapped role and updates them, but only when that site's own import log shows it created
the user and its rollback took them away. Another site's user is never taken, even under the same owner string; the
import fails on the existing login.

An import whose template has `rules.missing` fires it from its missing-entries phase, once for each post of the
template's owner that the feed no longer lists and that the phase moves to the Trash (`action` `trash`) or unpublishes
to a draft (`unpublish`). Its `job_id` is the import, `key` the post's key, and `changes` the status change
(`{"field": "status", "before": "publish", "after": "trashed"}`, or `"draft"`). It fires after the change, so the post
is already in the Trash or a draft. With the Trash turned off the phase refuses `trash` before it starts, so nothing is
deleted by choice; if a plugin's filter makes `wp_trash_post()` delete the post anyway, the action is `delete`. A phase
that is refused (more missing than `maxPercent`, an owner shared with another saved source) or skipped (a feed with no
keyed record, or a schedule saved before it could choose a setting) fires nothing, and neither does a dry run. If
PHP stops a step between the change and the hook, the next step (or the cancel, or the rollback) finishes the removal
and fires the hook: at least once for each removal, as for `record_written`. Rolling the import back brings each post back and fires
`record_written` with `action` `restore`.

A template with `children` writes each child record as a post of its map's post type, and fires `record_written` for
it with `parent_id`, the parent's post. When the feed no longer lists a child under a parent it read, and the map says
`missing: unpublish` or `trash`, the import's child step fires `record_removed` for it, with `parent_id`; so does the
missing-entries phase for each child it takes along with a parent it removes (the milder of the two actions). A
rollback's `record_written` and `record_removed` for a child carry `parent_id` too, while the child's post still names
its parent.

No hook fires when an editor brings a trashed post back from the Trash; a listener that needs to know can use core's
`untrashed_post` action.

A rollback removes only what its journal shows the import created, and keeps an entity others have built on since: a
post with comments, menu items or child entries (other than the child posts the same rollback removes first), a user who has posts or comments or has ever signed in or set a
password (noted in the user meta `_flux_importer_signed_in`), a term with entries filed under it. The images and files the import itself stored for a post are not counted as built
on it: once the posts are rolled back, each attachment the import created is deleted unless something else still uses
it (another post's featured image, content, gallery or meta, a term's image, the site icon or logo, or another import
that wrote a record using it, which a rollback always keeps), and the `flux_importer/attachment_in_use` filter below
can keep one too. A kept entity fires nothing. A rollback can be closed in the admin: the scheduler's tick carries it on
in the background, so these hooks may run in a cron request, as the user who started the rollback.

## `flux_importer/job_finished`

```php
do_action( 'flux_importer/job_finished', int $job_id, array $summary );
```

Runs once each time a run ends; listeners must be idempotent. A run ends when the import or rollback reaches `completed`,
`failed` or `cancelled`. A failed import that is resumed starts a new run, so when that run ends this runs again with
its new status. Cancelling an import that had already failed ends no run, so nothing runs. The same run is never
announced twice, however often it is finalised.

| Key | Type | Value |
| --- | --- | --- |
| `status` | `string` | `completed`, `failed` or `cancelled` |
| `counters` | `array<string, int>` | `created`, `updated`, `unchanged`, `locked`, `conflict`, `failed`, `filtered`, `reverted` (a rollback's entities deleted, restored or brought back) |
| `template_id` | `string` | The template the job ran |
| `schedule_id` | `?string` | The schedule that started the job, or null |
| `origin` | `string` | `wizard`, `schedule`, `cli` or `api` |
| `kind` | `string` | `import`, or `rollback` (a rollback can be paused and resumed, not cancelled) |

```php
add_action( 'flux_importer/job_finished', function ( int $job_id, array $summary ): void {
	if ( 'failed' === $summary['status'] ) {
		wp_mail( get_option( 'admin_email' ), 'An import failed', sprintf( 'Job %d failed.', $job_id ) );
	}
}, 10, 2 );
```

## Actions for add-ons

These let an add-on follow a source's changes and start its schedules when the source tells it something changed
(Flux Importer Pro's push for Shopify and WooCommerce). Source and schedule IDs are UUID strings, as everywhere in the
plugin. A listener that throws is logged with `error_log()`, by its exception's class only (never its message), and
changes nothing else: the save, the delete or the tick goes on.

An add-on reaches the scheduler through the plugin's container, after checking that this version has the method:

```php
$scheduler = \FluxImporter\Plugin::getInstance()->container()->get( \FluxImporter\Schedules\Scheduler::class );
if ( method_exists( $scheduler, 'markDueSoon' ) ) {
	$scheduler->markDueSoon( $source_id );
}
```

### `flux_importer_source_saved` and `flux_importer_source_deleted`

```php
do_action( 'flux_importer_source_saved', string $source_id, array $config, ?array $previous_config, string $kind );
do_action( 'flux_importer_source_deleted', string $source_id, array $config, string $kind );
```

`flux_importer_source_saved` runs after a source is created or updated through the plugin's routes (the Sources
screen), a rename included. `$previous_config` is the config before the save, and null for a new source.
`flux_importer_source_deleted` runs after a source is deleted, with the config it had. `$kind` is the source's kind
(`shopify`, `woocommerce`, ...), which isn't part of its config and can't be read once the source is deleted. A URL
source has no config, so its configs are `[]`, and its kind is `url`. A listener registered with fewer accepted
arguments gets the first ones. A save the routes refuse fires nothing, and neither do the plugin's own writes to the source,
such as a fetch recording what it read. The constants are `SourcesEndpoint::SOURCE_SAVED` and
`SourcesEndpoint::SOURCE_DELETED`.

### `flux_importer_run_finished`

```php
do_action( 'flux_importer_run_finished', string $source_id, string $schedule_id, string $outcome );
```

Runs once each time a schedule's launch ends, in the tick, often as the schedule's owner. `$outcome` is `completed`,
`failed` or `cancelled` when the launch's job ended; `unchanged` when the feed hadn't changed, so no job ran; `busy`
when another import of the template held it; and `failed` when the launch failed before it had a job. A run committed
what it fetched when the outcome is `completed` or `unchanged`. A `busy`, `failed` or `cancelled` outcome commits
nothing, so whatever the source told the add-on waits for the next run; don't mark the schedule again for those. The
constant is `Scheduler::RUN_FINISHED`.

### `Scheduler::markDueSoon()`

```php
$count = $scheduler->markDueSoon( string $source_id );
```

Marks each schedule of the source due at the earliest moment the push trigger's rules allow, and answers how many it
marked or deferred. A paused schedule, a busy one and one whose template imports users are left alone; a busy one's
moment is its run's end, so listen to `flux_importer_run_finished` and mark it again then. One whose last trigger was
less than 60 seconds ago is deferred to that trigger plus 60 seconds, not refused, with a tick scheduled for then. Any
other is due at once, with a tick at once. The run starts in the tick, under the schedule's lock, as a webhook's does.
A mark counts as the schedule's last trigger, as the push trigger's does, so the schedule's trigger URL answers `429`
for the 60 seconds after it.

## Filters

The filters the importer applies while it maps and writes a record stay as they were, `flux_importer/field_prefixes`
and `flux_importer/destinations` among them. A prefixed destination can implement
`FluxImporter\Destination\JournaledFieldInterface` (its `metaKeys( $entity, $name )` names the meta keys its `write()`
stores), so the run journal keeps those keys and a rollback puts them back. One that doesn't is left as the import
wrote it, and the rollback's row warns `rollback_partial`. On a user target the importer never lets a prefixed
destination write the user meta that holds roles (`<prefix>capabilities`, `<prefix>user_level`, any site's): the key
after the prefix, and each meta key `metaKeys()` names, is refused as `capability_meta`, and a key WordPress would
store without its backslashes as `meta_key_backslash`. A key written to a user must be plain ASCII (`A-Z`, `a-z`,
`0-9`, `_`, `-`), or it is `meta_key_invalid`. A destination that implements `JournaledFieldInterface` is judged by the
keys its `metaKeys()` names, when a job is created and before each write; one that doesn't is judged only by the key
after its prefix, so a destination that writes user meta under another name must refuse role and capability keys
itself. The same holds for an `acf:` field whose ACF key or group resolves to another meta name: the importer judges the
name in the template, so a site's administrator shouldn't define ACF user fields named after capability keys. The actions `flux_importer/before_import`, `flux_importer/after_import`
and `flux_importer/import/*` of the development versions were removed, with the engine that fired them, before 1.0.0;
use the hooks above instead.

### `flux_importer/attachment_in_use`

```php
apply_filters( 'flux_importer/attachment_in_use', array $users, int $attachment_id, int $import_id );
```

Runs before a rollback deletes an image or file the import stored. `$users` lists what the importer found using it,
as its row shows them (`post 12`, `term 3`, `import 41`, `the site logo`); it is deleted only when the list comes back
empty. A plugin that keeps attachment ids where the importer can't see them (its own meta or tables) adds a short name,
and the rollback keeps the attachment with `attachment_in_use` "Used by <name>; it is kept". The deletion is
permanent, so add a name when unsure. A listener that returns anything but an array is ignored: the list the importer
found stands.

### `flux_importer/source_setups`

```php
apply_filters( 'flux_importer/source_setups', array $setups );
```

Adds setup options to the Sources dialog's Kind picker, after the source kinds. A setup is a form whose values an
add-on's own REST route turns into a source of a kind that already exists, such as Flux Importer Pro's "SQL Server
(through Flux Relay)", which checks Relay and saves a URL source. Each entry is an array:

| Key | Type | Value |
| --- | --- | --- |
| `id` | `string` | 1-64 characters from a-z, 0-9 and -, unique among the setups |
| `label` | `string` | What the picker shows, 1-100 characters |
| `form` | `array` | A form as `FluxImporter\Sources\Provider\DescribesForm::form()` returns it: `label`, optional `notice`, and `fields` |
| `endpoint` | `string` | The REST route the dialog posts to, without the leading slash: `<namespace>/v<n>/<path>`, at most 200 characters |

The dialog shows the form with the same fields as a source kind's, then posts `{ "name": <the source's name>,
"values": { <field>: <value> } }` to the endpoint, secrets included as typed (the dialog saves no credential for a
setup). The route checks its own permission and answers `201` with `{ "source": <the saved source, as
GET sources/{id} shows it>, "message": <optional text for the admin> }`, or an error whose `code` and `message` the
dialog shows next to the fields; a message that quotes a field's name in double quotes (`"token"`) shows next to that
field. A malformed entry is left out of `GET flux-importer/v1/sources/kinds`, with a `_doing_it_wrong` notice, and
never stops the site.

### `flux_importer/push_keys`

```php
apply_filters( 'flux_importer/push_keys', array $keys, string $kind, array $config );
```

Names the config keys push owns for a provider source of `$kind` with `$config` (`connectors.md` §11.6): its toggle
field first, then any push-only secret and the secret field its receiver names (Flux Importer Pro answers `push`,
plus Shopify's `webhookSecret` with an access token). A schedule's source pin leaves each out, as a config key and as
a name in the config's `credentials` map, so turning push on or off, or setting or rotating a push-only secret,
pauses no schedule; every other change to the config still does. The first name must be a `boolean` field of the
kind's form, and every other name an optional `secret` or `secret-textarea` field (never `credentials`): any other
name, such as `store`, `shop`, `resource`, `status` or `auth`, still pins, with a `_doing_it_wrong` notice, so no
listener can let a change of what is fetched past the pin. A fetch token is a secret field too; naming one only skips
the pause for a rotated token, which isn't another source. `$keys` starts empty; a listener that returns anything but an array is ignored, and so is an entry that is
not a string. A URL source's pin never asks. No pin is rewritten: a config holding none of the keys pins as it always
did, so hook the filter in the same release that first writes them (a schedule whose source already holds one when
the filter starts naming it pauses once).

### `flux_importer/presets`

```php
apply_filters( 'flux_importer/presets', array $presets );
```

Offers presets in the New import wizard: a ready mapping for a well-known feed shape, such as Flux Importer Pro's RSS
or Atom feed and Google Merchant feed. The free plugin offers none of its own; with no listener, Source shows no
"Start from a preset" group and `GET flux-importer/v1/presets` and `POST flux-importer/v1/presets/apply` answer
`404 NO_PRESETS`. Each entry is an array:

| Key | Type | Value |
| --- | --- | --- |
| `file` | `array` | A preset file as `docs/shared/presets/README.md` in the emdash repo defines it (`"format": "fluximporter.preset"`), decoded from JSON |
| `require` | `callable(): ?WP_Error` | The add-on's check, asked before a preset is applied: `null` lets it apply; a `WP_Error` is the answer, with its `status` (403 when it names none) and `refusedBy: "extension"` added to its data, so the wizard says the preset isn't available and then gives the error's message |

A preset file's optional `sources` names the source kinds it is offered for: 1 to 16 of `url`, `upload` or a
provider's kind. Without it the preset is offered for every source. `GET flux-importer/v1/presets?sourceKind=<kind>`
lists only the presets offered for that kind, which the wizard asks once the data is chosen; `presets/apply` doesn't
check it.

Listing the presets asks no `require`, so the wizard can show what is offered. Applying one does: `presets/apply`
asks `require` first, then finds the variant of the preset that the chosen data matches (`400 PRESET_NO_MATCH` when
none does) and, for a post type, maps each role to its `wordpress` target where that post type has it
(`post_thumbnail` needs featured images; a taxonomy must be registered for the post type). The roles it can't place are
listed under the mapping: the answer names them in `unmatched` and gives each one's label and mapping in `roles`, as
EmDash does. When the admin then picks another post type on Map, the preset's rows are cleared and it is applied
again for that post type. What the wizard then holds is an ordinary, unsaved template: it never sets `rules.missing`,
and once saved it runs whether or not the add-on is still active. An entry with a problem, an id another entry already
uses, or no callable `require` is left out with a `_doing_it_wrong` notice, and never stops the site.
