# Flux Importer

WordPress plugin that imports data from APIs and files into WordPress posts, users and taxonomy terms.

## Status

Work-in-progress rewrite. See `RECREATE_PROMPT.md` for the full product spec and `docs/superpowers/specs/` for per-slice designs.

## Multisite

Each site of a network keeps its own templates, sources, schedules, jobs and settings. Activated for the whole
network, the plugin installs as many sites as about ten seconds allow, and the rest on their first request; a site
added later is installed as it is made. A deleted site loses the plugin's tables, options, scheduled ticks and
`uploads/…/flux-importer/` files.

Things to know:

- A site deleted while the plugin is active on that site alone (not network-wide) keeps the plugin's tables: WordPress
  doesn't load a plugin that is only active on the site being deleted, so nothing runs to drop them. Uninstalling the
  plugin drops the tables of sites that no longer exist.
- Users belong to the whole network. Rolling back an import on one site takes the users it created off that site and
  keeps their accounts. Importing the same records again with the same template owner adds them back, while the
  site's import log still shows that import and its rollback; a user another site imported is never taken over.
- Uninstall on a large network may need more than one request: if it runs out of time it says so, and deleting the
  plugin again goes on where it stopped. `wp plugin uninstall` (WP-CLI) has no time limit.
- Network deactivation removes the scheduled ticks of every site that has one. On a very large network the request
  can run out of time; the plugin then stays active, and deactivating it again finishes the job.

## Development

```bash
composer install
composer test
composer phpstan
composer style:check
```

Slice A (this branch) ships only the foundations: plugin bootstrap, activation, database migrator, DI container, REST controller. No endpoints, no UI yet.

## Credits

The admin screens use three fonts, bundled in `assets/admin/fonts/` and never loaded from a font host, each under the
SIL Open Font License 1.1 (the licence texts are beside the fonts):

- [Inter](https://github.com/rsms/inter), copyright 2016 The Inter Project Authors (`OFL-Inter.txt`);
- [Space Grotesk](https://github.com/floriankarsten/space-grotesk), copyright 2020 The Space Grotesk Project Authors
  (`OFL-SpaceGrotesk.txt`);
- [JetBrains Mono](https://github.com/JetBrains/JetBrainsMono), copyright 2020 The JetBrains Mono Project Authors
  (`OFL-JetBrainsMono.txt`).

The files are the Latin and Latin Extended subsets of each variable font, as Fontsource publishes them (version 5.3.1).
