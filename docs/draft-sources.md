# Sources that read drafts

Some Flux Importer Pro sources can read content that isn't published at the source:

| Source | Setting that reads drafts |
| --- | --- |
| Sanity | Documents: **With drafts** (`perspective: drafts`) |
| Strapi | Status: **Draft** (`status: draft`) |
| Ghost | Posts: **All, with drafts and scheduled** (`status: all`) |
| Contentful | API: **With drafts (preview)** (`api: preview`) |
| Notion | **Include archived pages** (`archived: true`) |

An import from such a source that publishes posts carries a warning in the wizard, the schedule dialog and on every
job (a dry run, a re-run, a schedule's or an agent's), as one from a WordPress, Shopify or WooCommerce source does
(connectors.md §2.18.5, D72). Unlike those, there is no filter to add instead: the records don't say which ones are
drafts. The warning goes when the job writes drafts (the wizard's **Status: Draft**, a schedule's **Save them as
drafts**, or `publish: false` through REST and WP-CLI), or when it is dismissed for the template.

## Draft only applies to new posts

Writing drafts sets the status of the posts an import **creates**. A post that is already published stays published
when a later run updates it, so a draft-mode re-run puts the source's draft content on the live post in place.

To keep published posts as they are:

- tick **Never overwrite fields edited in the admin** (the template's `protectEdited`), so fields someone edited in
  WordPress keep their values (the other fields still take the source's draft values); or
- keep a separate import for drafts that writes somewhere else, such as another post type or a staging site, so its
  records never reach the posts the published import wrote.
