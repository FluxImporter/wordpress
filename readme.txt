=== Flux Importer ===
Contributors: d1sabled
Tags: import, csv, json, xml, scheduled import
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Import CSV, JSON, XML and Excel files, and live URL feeds, into posts, pages, users and terms. Preview a dry run, schedule it, roll it back.

== Description ==

Flux Importer brings data from files and APIs into WordPress. A wizard maps the source's fields to WordPress fields, a dry run shows what would change before anything is written, and every import can be rolled back.

**Sources**

* Upload CSV (any delimiter), JSON, JSON Lines, XML or Excel (XLSX) files.
* Fetch a URL feed, with a saved header or token for APIs that need one, and page through APIs that split their results.
* Save sources and reuse them in templates and schedules.

**Destinations**

* Posts, pages and any public post type, with custom fields, taxonomies, authors, parents and dates.
* Users, with a role (a role that could take over the site is refused), and taxonomy terms.
* Images and files from URLs, as featured images, in the content, or in custom fields.
* Content as HTML, Markdown or plain text, sanitised as WordPress sanitises post content, or built from a block pattern with placeholders.

**Safe, repeatable imports**

* A dry run plans every record first: what would be created, updated, left unchanged or fail, and why.
* Each record has a key, so running the same file again updates what changed and leaves the rest alone.
* Record rules filter records and decide what happens to existing entries. Entries that disappear from the source can be moved to the Trash or unpublished, with a limit that stops an empty feed from removing everything.
* Roll back any import: it restores what it changed and removes what it created.
* Every run keeps a log of each record, downloadable as CSV.

**Schedules**

* Run a saved template on a URL source every hour, day or week, or on a cron expression (times in UTC).
* Runs work on shared hosting: they go in steps that fit the host's time limit, through WP-Cron, a real cron job calling a token-protected endpoint, or a webhook trigger from another system (never for a schedule that imports users).
* Email a run's summary to the addresses you enter, after every run or only when something fails.

**More**

* Optional AI help through WordPress's AI Client (WordPress 7.0 or later), with the provider you connect under Settings > Connectors: suggested field mappings, and Detect with AI for what a source should import into. On older WordPress versions the AI help is off; everything else works the same.
* Optional Agent access: AI agents can list templates and run imports of content and terms through the WordPress Abilities API (WordPress 6.9 or later) or the plugin's REST route, always with a dry run first. The agent tools never import, change or roll back users. It is off until an administrator turns it on.
* Templates export as JSON and import on another site, including EmDash sites running Flux Importer for EmDash.
* WP-CLI commands, and REST routes for administrators.
* Works on multisite: each site keeps its own templates, sources, schedules and imports.
* Developer hooks after each record and each run. See `HOOKS.md` in the plugin folder.

== Installation ==

1. In the admin, go to Plugins > Add New, search for "Flux Importer" and install it, or upload the zip under Plugins > Add New > Upload Plugin.
2. Activate it. On a network, it can be activated for the whole network or site by site.
3. Open Flux Importer > Imports and choose New import.

Only administrators (users who can `manage_options`) see the plugin's screens and use its routes and commands. Importing users also needs WordPress's own user capabilities: creating a user takes `create_users`, updating one takes `edit_user` for that user, and giving a role takes `promote_users`. On a network, only a super admin (or a site admin, where the network lets site admins add users) can create users, and each new user must meet the network's sign-up rules, as on the Add New User screen: a username of lowercase letters and numbers, and an email address the network allows. A scheduled import runs as the administrator who scheduled it; a WP-CLI import of users needs `--user=<administrator>`. An import or a rollback never changes a user who can manage the site or its users (for example, a member promoted to administrator since), nor a super admin on a network, and a rollback puts a role back only with `promote_users`. A blank role cell leaves an existing user's roles as they are. A record the user running the import may not write fails with a message that says so. A password from the source is set only on a user the import creates; an existing user's password is never changed.

It needs PHP 8.1 or later with the mbstring extension, and the cURL extension for URL sources; almost every host has both.

== Frequently Asked Questions ==

= Which files can I import? =

CSV, JSON, JSON Lines, XML and Excel (XLSX) files, up to your site's upload limit, from an upload or a URL.

= Can I check an import before it writes anything? =

Yes. Every import starts with a dry run, which plans each record and writes nothing. You run the import from its plan.

= Can I undo an import? =

Yes. Roll it back from the Jobs tab. A dry rollback first counts what it would restore, trash or delete.

= Does it need a server process or a long time limit? =

No. Imports and fetches run in short steps that fit a shared host's time limit, and schedules use WP-Cron. For exact timing on a busy or quiet site, call the plugin's cron endpoint from a real cron job instead.

= Who receives schedule notifications? =

Only the addresses an administrator enters in a schedule's Notifications setting. Nothing is sent when that list is empty.

Privacy: a notification email names the source and its host, and can include values from the imported records, such as a failed record's key and its error message. Enter only addresses that may see that data.

= What does the AI instructions setting change? =

It is added to the prompt of Detect with AI, and of nothing else. Field mapping suggestions don't use it.

= What do AI agents get access to? =

Nothing until an administrator turns on Agent access on the Settings screen's Advanced tab; it is off by default and stays off after an upgrade. Turned on, an outside AI tool can act on the site with the permissions of the administrator whose application password or sign-in it uses: the plugin registers its eight tools as abilities (WordPress 6.9 or later) and opens them on its REST route `flux-importer/v1/agent/<tool>`, and every call needs an administrator's credentials. Off, the route answers 403. The tools work on content and terms only: they never import, change or roll back users or roles. An agent can't create or change templates, imports always start with a dry run, and an upgrade that changes the tools turns access off until it is turned on again. Only the `wp flux-importer agent` command isn't covered by the setting: it needs shell access to the site.

= Does it work with EmDash? =

Templates are the same format on both platforms. Export one from a WordPress site and import it on an EmDash site running Flux Importer for EmDash, or the other way round, then re-map the fields to the new site.

= Is there a paid version? =

Flux Importer Pro adds FTP, FTPS and SFTP sources, and SQL Server through Flux Relay. Everything described here works without it.

== External services ==

Flux Importer calls no service on its own: it sends no telemetry, checks no licence, and makes no request when it is activated. It connects only to the services below, and only once an administrator has set them up.

= The AI provider connected to WordPress =

AI field mapping suggestions and Detect with AI go through WordPress's own AI Client (WordPress 7.0 or later), to the AI provider an administrator connected under Settings > Connectors. The plugin keeps no AI key and calls no AI service itself; with no provider connected, or on an older WordPress, it sends nothing. A suggestion sends the source's field names, up to five sample records (values cut short), and the fields the import can fill on this site with their labels, types and choices. Detect with AI sends up to ten sample records with the source's field paths, the site's post types and taxonomies, and the AI instructions an administrator wrote in Settings. The terms and privacy policy are those of the provider you connect.

= URL sources and media URLs =

The plugin fetches only the addresses an administrator enters: a URL source's address (and its next pages, on the same host, when paging is set up), and the image and file URLs a template maps from the imported records. The terms and privacy policy are those of the site you point it at. Credentials saved for a source are sent only to that source's host. These fetches go through the WordPress HTTP API, connect straight to the address the plugin checked, and don't use the site's HTTP proxy, which would look the address up again.

== Source code ==

The admin screens' JavaScript ships minified in `build/`. Its unminified sources are in `assets/admin/js/`, and `package.json` and `webpack.config.js` show how they are built (`npm install && npm run build`). The PHP libraries in `vendor-prefixed/` are league/commonmark and its dependencies, renamed into the `FluxImporter\Vendor\` namespace so they can't clash with other plugins' copies; the original sources are at https://github.com/thephpleague/commonmark.

== Screenshots ==

1. The Imports page: every run, with its status and what it changed.
2. The New import wizard maps the source's fields to WordPress fields.
3. A dry run's plan: what the import would create, update or leave alone, before anything is written.
4. Schedules run a saved template on a URL source, and email a summary.
5. Rolling back an import, after a dry rollback counts what it will undo.
6. Settings: Agent access for AI agents, off until an administrator turns it on, with the tools it allows.

== Changelog ==

= 1.1.0 =

* Changed: a re-import now writes the feed's value over a change someone made to an imported post, user or term in WordPress, even when the source didn't change, as Flux Importer for EmDash does. To keep editors' changes, tick "Never overwrite fields edited in the admin" (the template's `protectEdited`): the edited value then stays, and the record warns that it was left as it is. A field WordPress can't read back, such as one a destination plugin writes, is written when the feed's value changes, and never warned about.
* Child records: a template's children maps import each item of a list inside a record (a course's sessions, a product's variants) as a post of its own, linked to the record's post through post_parent, a meta field or an ACF field. The wizard's Map step has a Child records section, Preview lists the children under their record, and runs, rollbacks and the run log count them. The run log CSV ends with two new columns, map and parent_key.
* Dates can be read as RSS feeds write them: choose the date format "rfc2822". GMT, UT, US zone names such as EST, one-digit days, a missing or wrong weekday and two-digit years are all read. A date without a zone is read in the mapping's timezone.
* Image and file mappings take attachment objects (an object with a url and an id, or a list of them, whose first one is imported), as API sources such as Airtable write them. An attachment is stored once and reused by its id, even when its link changes, and it keeps its file name. When its link has expired, the error says so.
* A blank top-level slug (missing, null or only spaces) writes no slug: WordPress makes one, a draft keeps its slug empty until it is published, and an update keeps the post's slug. Before, the record failed with empty_slug.
* JSON keys that hold a dot are now offered as paths that always read their value: once a key in a path holds a dot, every key that isn't a plain name is written in backticks (`product-info`.`No. of units`). Before, a path such as product-info.`No. of units` was offered and read nothing in an import.
* OAuth credentials: the Credentials section can keep OAuth 2.0 credentials (client credentials, or a sign-in in your browser) for Google, Shopify or any provider, with their tokens encrypted, and a URL source can send a credential's token. Signing in and using a token need Flux Importer Pro.
* When a job for a WordPress, Shopify or WooCommerce source (from Flux Importer Pro) publishes, the wizard and the schedule dialog warn that it may publish what the source doesn't show publicly, and offer a filter and an unpublish rule instead. The warning can be dismissed for each template.
* An import from a source set to read drafts (Flux Importer Pro's Sanity with drafts, Strapi drafts, Ghost all posts, Contentful preview, or Notion with archived pages) warns when it publishes, as one from a WordPress, Shopify or WooCommerce source does. No filter silences it: import as drafts, or dismiss it for the template. Changing a source to read drafts sets its schedules to save drafts.
* A source's warnings about a fetch that still succeeded (such as a newer API version, or a list cut short) show on the fetch and on the jobs that import it.
* A saved source's list fields (such as the statuses and meta keys in Flux Importer Pro's dialogs) show their saved values when the source is edited, instead of a blank field that replaced the list when typed into.
* A fetch in several steps whose step was stopped right after it saved its file now starts its download again, instead of saving a cut-short file as finished, which a rule for missing entries could have acted on.
* Turning push on or off on a source, or changing its push-only secret, no longer pauses the source's schedules. Every other change to a source still pauses them.
* SQL sources from Flux Importer Pro (SQL Server, MySQL, MariaDB and PostgreSQL) are read as JSON Lines without asking.
* Batch time budgets use a steady clock (hrtime), so a server clock that jumps forward or back no longer cuts a batch short or lets it overrun. Every step still stops before its lease ends.
* A schedule switched to a template that imports users no longer runs from a webhook trigger made before the switch. The run is refused when it would start, and Run now still works.
* A user meta key is refused when the database check that decides whether it holds roles fails, instead of being accepted.
* Messages use the singular for one: "1 record had no readable key", "try again in 1 second" and "1 byte".
* JSONata expressions: a selector list such as a.b[[0..1]] on a single value gives that value, as Flux Importer for EmDash does (jsonata-php 0.2.3).
* For add-ons: presets, ready mappings for well-known feeds, through the filter flux_importer/presets. The New import wizard lists them under Start from a preset, only for the kinds of source each preset names. A preset reads the feed as it needs and maps it onto the chosen post type. Map lists any parts of the feed the post type has no field for, so they can be mapped by hand. The result is an ordinary template, and it never removes entries that leave the feed. Without an add-on, nothing changes.
* For add-ons: source providers can offer choice fields (a list their own REST route answers, or fixed options), take an uploaded file, name their output format and the keys that identify and link records, send requests to an address the admin typed with the same safety checks as URL sources (public addresses only, no redirects), read their previous fetch's file, learn which source a fetch reads, give warnings, and declare a longer total time of up to 270 seconds.
* For add-ons: an attachment whose link expires (Notion's last an hour) can carry when it expires and a reference its source turns into a new link. Before downloading it, or once after a download is refused, the import asks the source for a new link and downloads that, at most 1,000 times per import. Images inside HTML content can carry the same data as data-flux-attachment-* attributes. Without an add-on, nothing changes.
* For add-ons: a source can sign the downloads of its own files. Its header goes only to the file's own host, is dropped at a redirect to any other host, and is never stored, logged or shown; a refused file says whether the source's sign-in or its permissions stopped it. As with a URL source's saved header, WordPress's own HTTP hooks and debugging plugins such as Query Monitor can see it.
* For add-ons: Scheduler::markDueSoon() marks a source's schedules due, the actions flux_importer_run_finished, flux_importer_source_saved and flux_importer_source_deleted follow runs and source changes, and the filter flux_importer/push_keys names the keys push owns. docs/hooks.md describes them.
* Updating adds child-record columns and an index to the plugin's tables (database version 21).

= 1.0.0 =

* First release. Imports CSV, JSON, XML and Excel files and URL feeds into posts, pages, users and terms, with a dry run, schedules, rollback, optional AI help through WordPress's AI Client and WP-CLI commands. Optional Agent access covers content and terms only, never users.
* Published date keeps each post's original published date on import (the template key `publishedAt`). It never schedules a post, works with drafts and with Publish at, and carries over to Flux Importer for EmDash.
