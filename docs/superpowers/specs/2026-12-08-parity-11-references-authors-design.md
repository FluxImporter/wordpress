# Parity slice 11 — references, authors and core-field values: design

Status: implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `docs/superpowers/plans/2026-11-30-wordpress-track.md`),
Task 16, its Global Constraints and decisions P4 and P6, and WordPress Rulings 49-51 (network users);
`docs/shared/template-format.md` §2 and §3 (emdash `dc4b934`); the site page `emdash/guides/taxonomies.md` ("Reference
fields") and `emdash/reference/template-format.md` (`reference`) (fluximporter-site `main`); EmDash `engine/links.ts`,
`engine/resolve.ts`, `emdash/lookups.ts`, `emdash/content.ts` and the spec
`2026-10-27-flux-import-m4b-taxonomies-references-design.md` (emdash `dc4b934`).
Predecessor: parity slice 10 (WordPress `38b3c66`); multisite users (Task 32, WordPress `74e9d66`)

---

## 1. What this slice delivers

- **The `reference` mapping type runs.** P6's `not_supported_yet` refusal goes. A `reference` mapping links a post to
  posts of the template's own post type, found by ID, slug or import key, and writes their IDs.
- **Value rules for four core fields**, checked for every record before it is planned, so a dry run reports what a
  real run would hit:
  - `post_author`: an existing user of this site, by ID, then login, then email; never created.
  - `post_parent`: a `reference` resolves to an ID; a `text` or `number` value must be the ID of a post of the same
    type.
  - term `parent`: a term of the target taxonomy, by slug, then name, then ID.
  - `role`: an existing role, and never one that can manage the site or its users.
- **The wizard** offers the `reference` type for `post_parent` and custom fields of a post target, with its two
  settings.

Out of this slice: references to other post types, to users or to terms (a later slice may widen the target, D2);
`bylines` and `translationOf` stay ignored on WordPress (`template-format.md` §5).

## 2. Decisions

| # | Decision | Why |
| --- | --- | --- |
| D1 | **Converting a `reference` value** is EmDash's `referenceConverter`: an array is taken item by item, anything else as text split on `separator` (default `,`); items are trimmed, and empty items and exact duplicates dropped (the first kept); at most 50 items (`too_many_items`, "`<n>` items; at most 50 are allowed"), or 1 into `post_parent` ("… at most 1 is allowed"); each item at most 200 characters, 256 with `match: "key"` (`too_long`, `"<first 40>…" is longer than <n> characters`); an object, or an object inside the array, is `not_scalar`. No item is an empty value. | `links.ts:9` (`MAX_REFERENCES = 50`), `:14-16`, `:87-116` (`linkItems`), `:133-155` (`referenceConverter`); `isSingleReference` `:125-127` — WordPress's single field is `post_parent`. |
| D2 | **What a reference links to: posts of the template's own `target.postType`.** It is valid only for `"entity": "post"`, and only into `post_parent`, `meta:<key>`, `acf:<field>` or a registered `<prefix>:<name>`. Any other entity, or any other core field, is a template problem at `fields.<key>` when a job is created. Every mode looks among posts of the type in any status but `trash` and `auto-draft`, as `post_status: "any"` does. | The brief: "the same post type unless the slice spec widens it". EmDash's target is the field's `targetCollection`; WordPress meta has no field to name one, and the import's own post type is the case the guide leads with ("import the authors first, then point the books' `author` field at the author's key"). EmDash excludes trashed entries too (M4b F9). |
| D3 | **`match: "id"`** finds the post with that ID; the item must be the ID's own digits (`12`, not `012` or `12.0`), as EmDash's returned `id` must equal the value. **`"slug"`** finds the post whose `post_name` equals the item exactly (a non-ASCII item is also tried in the percent-encoded form WordPress stores). **`"key"`** finds the post the plugin imported with that key (the meta `_flux_importer_key`), whatever template wrote it, compared exactly (the meta column's collation ignores case and accents; fix round 1, M1). A miss is `reference_not_found`, with EmDash's messages for a post type: `No post of type "book" has the ID "12"`, `… has the slug "x"`, `No post of type "book" was imported with the key "x"`. | `resolve.ts:603-609` (`NOT_FOUND_BY`); `lookups.ts:122-145` (`findEntry`, exact match); `resolve.ts:550-583` (`findReference`: the key through the link, then the source ID). |
| D4 | **Ambiguity.** Two posts with the key are `ambiguous_source_id` ("More than one post of type "book" has the key "x""), as EmDash's `findBySourceId` refuses. Two posts with the slug (pages under different parents can share one; EmDash slugs can't) are `ambiguous_reference` ("More than one post of type "page" has the slug "x""), a WordPress-only code. | `content.ts:447-452`. |
| D5 | **What is written.** `post_parent` gets the one ID (an empty value: `0`, the top level, as before). Meta, ACF and prefixed targets get the IDs as a PHP list of integers, in the source's order, which meta serialises and ACF's relationship and post-object fields accept; an empty value deletes the meta key (ACF: `null`), as `template-format.md` §3 does for every empty value. | EmDash keeps a reference as a list of entry IDs (parent side ordered, M4b "Diff"). One shape whatever the item count, so a value never flips between an ID and a list. |
| D6 | **A dry run and keys it would create.** In a dry run, a `match: "key"` item that finds no post but names the key of an earlier record of the same dry run planned as a `create` counts as found; the change shows it as `<key> (new post)`. `id` and `slug` can't be foreseen: the dry run reports `reference_not_found` where the real run finds the post (the guide's documented limit). A real run never reorders: a reference to a later record fails, and **Retry failed records** or a second run resolves it. | `resolve.ts:651-654` (`own && ctx.dryRun && ctx.plannedKey`); M4b "Forward references". |
| D7 | **`post_author`** (any mapping type but `reference`): the value as text (`5` from a number), trimmed; a canonical ID (`/^[1-9][0-9]*$/`) is tried as a user ID first, then the text as a login, then as an email (`get_user_by()`). A user found must be a member of the current site (`is_user_member_of_blog()`); a network user who isn't is skipped, as if not found. No match: `author_not_found` ("No user of this site has the ID, login or email "x""). An empty value keeps the old behaviour (`0`). No user is ever created. | The brief. **Multisite** (Rulings 49-51 make users network-aware, and leave this open): EmDash's nearest rule is a byline, which must exist in the site's own data ("Bylines are never created", `byline_not_found`); a post on this site credited to someone who can't sign in to it would be a hidden grant. So a non-member is `author_not_found`. |
| D8 | **`post_parent` from `text` or `number`**: the value as text, trimmed; `0` is the top level; otherwise it must be the canonical ID of a post of the template's post type (not `trash` or `auto-draft`). Anything else is `parent_not_found` ("No post of type "page" has the ID "x""). | The brief. A slug or key parent goes through `reference`, which says how to match. |
| D9 | **Term `parent`** (`"entity": "term"`): the value as text, trimmed; matched in the target taxonomy by slug (`get_term_by('slug')`, as the taxonomy mapping's `match: "slug"` does), then by name (exactly, then ignoring case when only one term matches; two are `ambiguous_term`), then as a canonical term ID of the taxonomy; `0` is the top level. No match: `parent_not_found` ("No category term has the slug, name or ID "x""). Terms are never created here. | The brief. `ambiguous_term` and the name rule are the taxonomy mapping's (`TermResolver::byLabel`, EmDash `matchTerm`). |
| D10 | **`role`** (`"entity": "user"`): the value as text, trimmed, must be a role key of this site (`get_role()`), else `role_not_found` (""x" is not a role on this site"). A role granted `manage_options`, `promote_users`, `edit_users`, `create_users`, `delete_users`, `install_plugins`, `install_themes`, `activate_plugins`, `edit_plugins`, `edit_themes`, `update_core`, `edit_files` or any `manage_network*` capability (widened by Rulings 59 and 60) is refused with `role_not_allowed` ("The role "administrator" can manage the site or its users (manage_options), so an import can't give it"), so a feed can't create administrators or user managers. An empty value keeps the old behaviour. The checked role is also the one a network user is added back with (Ruling 51). | The brief. |
| D10a | **Capability meta** (Rulings 59, 60). A key is judged as WordPress stores it: `update_metadata()` and `delete_metadata()` run it through `wp_unslash()`, so `meta:wp_\\capabilities` is stored as `wp_capabilities`. Any `meta:` or `acf:` key, and a registered destination's key on a user target, that `wp_unslash()` would change is the problem `meta_key_backslash`. A user target never writes the user meta that holds roles: `<prefix>capabilities` or `<prefix>user_level`, where `<prefix>` is the base table prefix alone or followed by a site ID and `_` (every site of a network), through `meta:`, `acf:` or a registered destination. The stored key is folded as the meta column's collation compares it (case, accents, ignorable characters, trailing spaces) and, on the site, compared by the database itself with exactly those keys (the base prefix's, and the site's that a key names), so a plugin's `wp_myplugin_capabilities` stays allowed. It is the problem `capability_meta` at `fields.<key>` when a job is created, and the writer refuses both again before writing anything, for a template stored before the check. An unprefixed `capabilities` grants nothing and stays allowed. | A feed must never escalate privileges through a mapping (Rulings 59, 60). |
| D10b | **Plain ASCII user meta keys** (Ruling 62). Every key written to a user, through `meta:`, `acf:`, a registered destination or the keys a `JournaledFieldInterface` destination names, must match `^[A-Za-z0-9_-]+$` once stored; anything else is `meta_key_invalid`, at job creation and again before the write. Then the case-insensitive capability test is exact, and no look-alike (`wp_٢_capabilities`, `wp_2＿capabilities`, which MySQL collates with `wp_2_capabilities`) reaches the database. As a backstop the database compares the key, under the `meta_key` column's own collation, with both keys of every site (`get_sites()`), in one `IN`, remembered for the request. The backslash rule now covers every registered destination on any entity. | The PHP fold couldn't follow every collation equivalence (re-review 2, I-N2); refusing anything outside plain ASCII stops chasing look-alikes. |
| D11 | **Where the rules run.** `LinkResolver::resolve()` runs in `JobRunner::decide()` after the template maps the record and before media and the plan, and only when the mapping had no error, as EmDash resolves links before it plans. It replaces each value with what is written (IDs; the role as given) and adds its errors to the record with the field's name, so the record fails without a write. The plan then compares, fingerprints and shows the IDs. | `links.ts:1-5` ("the resolver looks them up before the record is planned"). |
| D12 | **Codes.** `reference_not_found`, `ambiguous_source_id`, `ambiguous_term`, `too_many_items`, `too_long` and `not_scalar` are EmDash's. `author_not_found` and `role_not_allowed` are the brief's. `ambiguous_reference`, `parent_not_found`, `parent_loop` and `role_not_found` are WordPress's own: EmDash has no slug clash, no core parent and no roles. All are record errors. | |
| D13 | **Lookup fields are never suggested** (fix round 1, Ruling 58). Name matching and the AI's mapping answer never fill `post_author`, `post_parent` or `role`: each looks up an existing user, post or role, which a column of that name seldom holds (a byline, a parent's key, a role's label), so a suggestion would fail every record. The Map step says so in one line ("Author and Parent look up existing users and posts, so they aren't suggested."; for users, "Role looks up an existing role, so it isn't suggested."). Term `parent` stays suggested: its slug-or-name lookup takes what such a column holds. Choosing Linked posts for Parent starts Match by at Import key. | EmDash's `eligibleFields` leaves reference fields out with `reference_not_suggested` (`engine/suggest.ts:530-555`); bylines are never suggested. |
| D14 | **Parent loops** (fix round 1, I2). An update whose `post_parent` or term `parent` is the entity itself, or a post or term whose ancestors (walked up at most 100 levels) include the entity, fails with `parent_loop` ("The post 12 can't be its own parent", "The parent 14 is below the post 12, so it would make a loop"), in the dry run and the real run alike. A mapping the update doesn't write (`rules.updateFields`) isn't checked. A new entity can't make a loop. The real run writes record by record, so each record sees the parents the records before it wrote; a dry run reads the site with the parents its earlier records plan laid over it (from its own rows, so across steps too), and so gives the same answer for a feed that reorders the hierarchy (Ruling 60). | WordPress's `wp_check_post_hierarchy_for_loops` and `wp_check_term_hierarchy_for_loops` would store 0 instead, so the record and its fingerprint would say one parent and the site hold another. |

## 3. Interfaces

```php
final class ValueConverters {
    public const MAX_REFERENCES = 50;
    public const MAX_KEY_ITEM_LENGTH = 256;
    /** EmDash's `referenceConverter`: the items as a list of text, or null for none (D1). */
    public static function reference(array $o, bool $single): Closure;
}

final class LinkResolver {   // FluxImporter\Importer
    /**
     * Resolves the record's references and checks `post_author`, `post_parent`, term `parent` and `role` (D2-D11),
     * replacing each value with what is written and adding an error for each miss.
     *
     * @param (Closure(string): bool)|null $plannedKey A dry run's "did an earlier record plan to create this key".
     */
    public function resolve(Template $t, MappedRecord $mapped, ?Closure $plannedKey = null): void;
}

final class RecordRepository {
    /** Whether a row of the job before `$beforeSeq` plans a create with the key (D6). */
    public function plannedCreate(int $jobId, int $beforeSeq, string $key): bool;
}
```

`TemplateValidator::checkSite()` drops `not_supported_yet` for `reference` and adds D2's problems. `TemplateEngine`
converts `reference` mappings (D1). `RecordPlanner` keeps a planned key (a string) apart from IDs in its comparison.

The wizard (`fields.js`, `map/Fields.jsx`): `typesFor()` adds `reference` ("Linked posts") for `post_parent` and custom
fields of a post target; Details shows **Match by** (Post ID, Slug, Import key) and, except for `post_parent`,
**Separator**. No new styles.

## 4. Errors

| Code | Field | Status |
| --- | --- | --- |
| `reference_not_found`, `ambiguous_source_id`, `ambiguous_reference` | a `reference` mapping | `failed` |
| `too_many_items`, `too_long`, `not_scalar` | a `reference` mapping | `failed` |
| `author_not_found` | `post_author` | `failed` |
| `parent_not_found` | `post_parent`, term `parent` | `failed` |
| `ambiguous_term` | term `parent` | `failed` |
| `parent_loop` | `post_parent`, term `parent` (an update) | `failed` |
| `role_not_found`, `role_not_allowed` | `role` | `failed` |
| `capability_meta` | `meta:`/`acf:`/a registered destination on a user target: a template problem at job creation, and a record error at write time | job refused / `failed` |
| `meta_key_invalid` | a key written to a user that isn't plain ASCII: the same | job refused / `failed` |
| `meta_key_backslash` | a `meta:`/`acf:` key (or a destination's on a user target) that `wp_unslash()` changes: the same | job refused / `failed` |
| template problem (no code) | `fields.<key>`: a `reference` on a user or term target, or into another core field | job refused |

## 5. Tests

- WordPress suite: `ReferencesTest::test_reference_by_key_slug_id`, `AuthorsTest::test_author_by_id_login_email_never_created`,
  `UsersTest::test_role_administrator_refused`, `TermsTest::test_parent_by_slug_name_id`, with the misses, the dry
  run's planned key, an unchanged re-run, the template problems and the `post_parent` rules; multisite:
  `NetworkAuthorsTest` (a network user who isn't a member is `author_not_found`).
- Unit: `ValueConverters::reference` (D1), `TemplateEngine` maps references, `TemplateValidator::checkSite` (D2).
