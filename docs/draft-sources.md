# Sources that read drafts

Some Flux Importer Pro sources can read content that isn't published at the source:

| Source | Setting that reads drafts |
| --- | --- |
| Sanity | Documents: **With drafts (needs a token)** (`perspective: drafts`) |
| Strapi | Status: **Draft** (`status: draft`) |
| Ghost | Status: **All, with drafts and scheduled** (`status: all`) |
| Contentful | API: **With drafts (preview)** (`api: preview`) |
| Notion | **Include archived pages** (`archived: true`) |

An import from such a source that publishes posts carries a warning in the wizard, the schedule dialog and on every
job (a dry run, a re-run, a schedule's or an agent's), as one from a WordPress, Shopify or WooCommerce source does
(connectors.md §2.18.5, D72). Unlike those, there is no filter to add instead: the records don't say which ones are
drafts. The warning goes when the job writes drafts (the wizard's **Status: Draft**, a schedule's **Save them as
drafts**, or `publish: false` through REST or an agent), or when it is dismissed for the template.

## Schedules saved before the change

Saving a source with a change into one of these settings turns Publish off in every schedule of that source that had
it on, in the same save, and the Sources tab says how many: "2 schedules of this source now save drafts. Turn Publish
on in a schedule if you want drafts published." A save that keeps the setting changes no schedule, and changing the
source back to published content doesn't turn Publish on again. A schedule the save couldn't change is named in a
warning ("Schedule Nightly (…) still publishes: turn Publish off in it, so it saves drafts"), and schedules it
couldn't read at all in "The schedules of this source couldn't be checked: turn Publish off in each one that publishes,
so it saves drafts"; the source is saved anyway, and the Sources tab shows these as an alert. The schedules change in
the same request, right after the source is saved, not atomically with it: if the request dies in between, they keep
publishing, and their jobs still carry the warning. A job already running keeps the Publish it started with.

## Draft only applies to new posts

Writing drafts sets the status of the posts an import **creates**. A post that is already published stays published
when a later run updates it, so a draft-mode re-run puts the source's draft content on the live post in place.

To limit what a draft-mode run changes on published posts:

- tick **Never overwrite fields edited in the admin** (the template's `protectEdited`), so fields someone edited in
  WordPress keep their values (the other fields still take the source's draft values); or
- keep a separate import for drafts that writes somewhere else, such as another post type or a staging site, so its
  records never reach the posts the published import wrote.
