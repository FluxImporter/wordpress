=== Flux Importer ===
Contributors: d1sabled
Tags: import, csv, json, xml, scheduled import
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.1
Stable tag: 1.0.0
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

* Added: a source can sign the downloads of its own files, such as Flux Importer Pro's Akeneo media files and Drupal private files. Its header goes only to the file's own host, is dropped at a redirect to any other host, and is never stored, logged or shown; a refused file says whether the source's sign-in or its permissions stopped it. As with a URL source's saved header, WordPress's own HTTP hooks and debugging plugins such as Query Monitor can see it.
* Added: an import from a source set to read drafts (Flux Importer Pro's Sanity with drafts, Strapi drafts, Ghost all posts, Contentful preview, or Notion with archived pages) warns when it publishes, as one from a WordPress, Shopify or WooCommerce source does. No filter silences it: import as drafts, or dismiss it for the template. Changing a source to read drafts sets its schedules to save drafts.
* Changed: a re-import now writes the feed's value over a change someone made to an imported post, user or term in WordPress, even when the source didn't change, as Flux Importer for EmDash does. To keep editors' changes, tick "Never overwrite fields edited in the admin" (the template's `protectEdited`): the edited value then stays, and the record warns that it was left as it is. A field WordPress can't read back, such as one a destination plugin writes, is written when the feed's value changes, and never warned about.

= 1.0.0 =

* First release. Imports CSV, JSON, XML and Excel files and URL feeds into posts, pages, users and terms, with a dry run, schedules, rollback, optional AI help through WordPress's AI Client and WP-CLI commands. Optional Agent access covers content and terms only, never users.
* Published date keeps each post's original published date on import (the template key `publishedAt`). It never schedules a post, works with drafts and with Publish at, and carries over to Flux Importer for EmDash.
