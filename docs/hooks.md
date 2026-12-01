# Hooks

Flux Importer fires three actions that other plugins and themes can build on. Their names and argument shapes are
stable from 1.0.0: a context key may be added in a later version, and none is removed.

| Hook | Fires |
| --- | --- |
| `flux_importer/record_written` | After a record creates or updates an entity |
| `flux_importer/record_removed` | After an entity is trashed, unpublished or deleted by an import (reserved) |
| `flux_importer/job_finished` | Once each time a real import's run ends |

The constants are on `FluxImporter\Jobs\Hooks`: `Hooks::RECORD_WRITTEN`, `Hooks::RECORD_REMOVED` and
`Hooks::JOB_FINISHED`.

## What every listener must know

- **Dry runs fire nothing.** A dry run plans every record and writes nothing, so no hook runs.
- **Delivery is at least once.** An import runs in steps. If PHP stops a step after a record was written and its hook
  ran, but before the record was marked done, the next step finishes that record (writing it again only if the first
  write didn't complete) and fires its hook again. Write listeners that are safe to run twice for the same record:
  check before you add, or overwrite instead of appending.
- **A listener that throws doesn't stop the import.** The record is kept as written and gets the warning
  `hook_failed` ("A listener of flux_importer/record_written failed: ..."), which the job's records show. A throwing
  `job_finished` listener is logged with `error_log()`.
- **Listeners run as the import's user.** A schedule's import runs as the person who turned the schedule on; WP-CLI
  runs as the user `--user` names.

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
| `action` | `string` | `create` or `update` |
| `job_id` | `int` | The import job |
| `template_id` | `string` | The template the job ran |
| `schedule_id` | `?string` | The schedule that started the job (a UUID), or null |
| `owner` | `string` | The template's `owner`, or `''` |
| `key` | `?string` | The record's key value |
| `changes` | `list<array{field: string, before: mixed, after: mixed}>` | The fields the record changed; on a create, every field it set, with `before` null. A mapped `user_pass` is never passed: its `after` is the marker `"[set]"`, whatever type the template gives it |

A record the import finds unchanged writes nothing and fires nothing.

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

Reserved for the import's missing-records phase and for rollbacks, which come in a later version. Its context is
`record_written`'s, with `action` `trash`, `unpublish` or `delete`.

## `flux_importer/job_finished`

```php
do_action( 'flux_importer/job_finished', int $job_id, array $summary );
```

Runs once each time a run ends; listeners must be idempotent. A run ends when the import reaches `completed`,
`failed` or `cancelled`. A failed import that is resumed starts a new run, so when that run ends this runs again with
its new status. Cancelling an import that had already failed ends no run, so nothing runs. The same run is never
announced twice, however often it is finalised.

| Key | Type | Value |
| --- | --- | --- |
| `status` | `string` | `completed`, `failed` or `cancelled` |
| `counters` | `array<string, int>` | `created`, `updated`, `unchanged`, `locked`, `conflict`, `failed`, `filtered` |
| `template_id` | `string` | The template the job ran |
| `schedule_id` | `?string` | The schedule that started the job, or null |
| `origin` | `string` | `wizard`, `schedule`, `cli` or `api` |
| `kind` | `string` | `import` |

```php
add_action( 'flux_importer/job_finished', function ( int $job_id, array $summary ): void {
	if ( 'failed' === $summary['status'] ) {
		wp_mail( get_option( 'admin_email' ), 'An import failed', sprintf( 'Job %d failed.', $job_id ) );
	}
}, 10, 2 );
```

## Filters

The filters the importer applies while it maps and writes a record stay as they were, `flux_importer/field_prefixes`
and `flux_importer/destinations` among them. The actions `flux_importer/before_import`, `flux_importer/after_import`
and `flux_importer/import/*` of the development versions were removed, with the engine that fired them, before 1.0.0;
use the hooks above instead.
