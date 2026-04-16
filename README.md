# Flux Importer

WordPress plugin that imports data from APIs and files into WordPress posts, users and taxonomy terms.

## Status

Work-in-progress rewrite. See `RECREATE_PROMPT.md` for the full product spec and `docs/superpowers/specs/` for per-slice designs.

## Development

```bash
composer install
composer test
composer phpstan
composer style:check
```

Slice A (this branch) ships only the foundations: plugin bootstrap, activation, database migrator, DI container, REST controller. No endpoints, no UI yet.
