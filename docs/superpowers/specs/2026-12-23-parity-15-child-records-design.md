# Parity slice 15 — child records: design

Status: implemented; fix round 1 (review I1-I3, Minors) implemented
Spec authority: WordPress track plan (`FluxImporter/emdash` `.superpowers/sdd/integrations/wave-4/wordpress-track-plan.md`),
Task 34, its Global Constraints and "How a parity slice task runs"; `docs/shared/template-format.md` §13 and the shared
fixture `children-cases.json` on emdash PR #181 (branch `child-records-engine`, `7306e2b`), with the binding fix-round
readings C1, I1, I2 and I3 of the Task 41 review; EmDash `plugin/batch.ts`, `plugin/children.ts` and
`plugin/missing.ts` at that commit (inputs); EmDash Task 42 for the screens.
Predecessor: the add-on presets (WordPress `36bc857`), suggestion hints (`6406166`)

---

## 1. What this slice delivers

A template can import the items of an array inside each record as posts of their own, linked to the record's post: a
course's sessions, a product's variants. The template names up to two **child maps** under `children`
(`template-format.md` §13). Each child:

- is a post of its map's `target` post type, linked to its parent post through the field the map's `parent` names
  (`meta:<key>`, `acf:<name>`, a prefixed field or `post_parent`), holding the parent's post ID;
- is fingerprinted, journaled and rolled back on its own, and a changed child updates only that child;
- is left alone when it leaves the feed, unless its map says `"missing": "unpublish"` or `"trash"`, and then only the
  children of the parents the job read are candidates (scoped to their parent);
- fires `flux_importer_record_written` and `flux_importer_record_removed` with `context.parent_id`.

The wizard's Map step gains a **Child records** section; Preview lists each record's child rows under it, and the
counts read "4 children created" on Preview, Jobs, the run log and the summary mail. Children are free core: no
licence check.

## 2. Reading children

`TemplateEngine::children()` reads each map's array from the parent record as §13.1 says: a list gives one child per
object, an object gives one child (XML's single element), a missing path says nothing (the parent's children are left
as they are), `null` and `[]` mean none, and anything else fails the parent `invalid_children` with the fixture's
message. More than 1,000 children in one record fail it `too_many_children`
("The record has N children; the limit is 1,000"). `$parent` is bound in every child expression
(`CompiledExpression::evaluate($input, $bindings)`), and `$parent` anywhere else is a template problem.

## 3. Decisions

1. **A child is a template of its own.** `Template::child($name)` builds a template from the map: the map's target,
   key, slug and fields, plus the parent link field (a `number` mapping marked `__parentLink`, which the engine skips
   and the runner fills with the parent's post ID), the template's `source` **without its `filter`** (C1: the filter
   selects parents only), and of the rules only `mode` and `protectEdited`. It has no owner, so no `rules.missing` ever
   acts on a child (§13 "Owner"), and writing one clears an owner stamp it had.
2. **Row seqs in slots.** A job of a template with children stores `stats.childSlots = 1024`. Record `n`'s row has seq
   `n × 1024` and its children `n × 1024 + i + 1` (at most 1,000), so every list ordered by seq (Preview, the log,
   `Journal::next`) shows children right after their parent. Record numbers shown to people are
   `intdiv(seq, slots) + 1`. Jobs without children keep `slots = 1`, so nothing changes for them.
3. **Rollback order.** `Journal::next()` orders by `seq DESC, id DESC` (new index `job_seq`). A rollback undoes
   children before their parent, which deletes children the import created before the parent, and restores a removed
   parent before its children (its children's removals were journaled first, at lower seqs of the parent's block).
4. **Missing phase blocks.** The missing phase numbers its rows in blocks of `slots²` (1 when unscaled): a parent at the
   block's end, its cascaded children from the block's start. The parent is decided first; its children are removed
   only after its removal succeeded, or is planned in a dry run (I1). A plugin that refuses the parent's trash leaves its
   children untouched. The cascade's progress is saved after each child (`missing.cascade`), so an interrupted run
   resumes where it stopped, and repair finishes a parent whose cascade was cut.
5. **The cascade takes the milder action.** A removed parent's children of a map that removes are removed with the
   milder of the parent's action and the map's (`unpublish` beats `trash`); a map that leaves keeps them.
6. **The child step.** After the parents' missing phase, `ChildMissing` runs per removing map: a **count** stage, then
   an **act** stage, each bounded by the step budget (I2). Candidates are the posts linked to a parent the job read and
   wrote, of the map's post type, not trashed and not marked missing, whose key the job did not import (I3: a child
   found gone stops being one). A parent whose child had no key keeps all its children ("Children of some records were
   left as they are because a child had no key"). Over `maxPercent` (25 by default) of the map's linked children, the
   map is refused with EmDash's warning and the run pauses `missing_refused` like the parents' threshold. A map no
   record listed is skipped with "No record listed any <map>, so none were removed".
7. **Child keys are unique in a job.** A child whose key another child of the same map already took in the job fails
   `child_key_repeated` ("…make child keys unique, for example with $parent"); a refused child takes no key. A child
   whose link points at another parent is moved, with the warning "Moved from parent X to Y".
8. **A dry run's planned parent.** In a dry run a parent to be created has no post ID; its children's link field is
   planned as the parent's key, and nothing is written.
9. **Counters.** Children count apart: `childrenCreated`, `childrenUpdated`, `childrenRemoved` (an unchanged child
   counts nothing). Failures and locks count in `failed` and `locked` as a record's do. `childMissing.refused` makes the
   verdict `missing_refused`.
10. **WordPress-only template problems.** A child map needs `target` on WordPress (`target_required` from
    `checkSite`), only a `post` target, never the template's own post type nor another map's; the parent link can't be a
    core field other than `post_parent`; `children` needs a `post` template target and a json, jsonl or xml source; a
    child map can't fill a block layout (the layout is the job's, read for parents).
11. **Database version 21.** `fluximporter_records` gains `child_map`, `parent_key` and `children`;
    `fluximporter_journal` gains `child_map`, `parent_key` and the `job_seq (job_id, seq, id)` index. The parent link
    meta `_flux_importer_parent` (`<map>:<parentId>`) lets the child step find a parent's children and is restored by a
    rollback like the other owner meta.
12. **Screens.** Map's Child records section offers the sample's arrays of objects (top level or one object down),
    proposes the next free post type, a key joined to the parent's (`$parent.id & '-' & id`) when the parent's key is a
    plain path, a custom field `_<parent type>_id` as the link, and maps each column to a custom field of its name (a
    `title`/`name` column to the title). It asks for the post type, key, parent link, each column's field and what
    happens to a child that leaves. Next waits until each map has a post type. A template that can't have children
    (CSV, XLSX, a user or term target) loses them. Preview indents child rows under their parent with "sessions of
    C-101".

### Fix round 1

13. **A rollback removes a parent whose children link through `post_parent`** (review I1). `Revert::builtOn()` no
    longer counts the child posts the same rollback removed, or plans to remove, before reaching the parent
    (`RecordRepository::removedBy()`), so §13.2's WooCommerce case rolls back whole, and the dry rollback plans it.
14. **A kept child says its parent goes** (review I2, §13.5). A child the rollback leaves as it is, whose parent the
    import created, gets the warning `rollback_parent_removed`: "Kept its link to its parent <key>, which this
    rollback removes unless the parent changed since" (EmDash's wording: the parent's row comes after).
15. **Links found through an index** (review I3). Each link also has a lookup meta key
    `_flux_importer_parent:<map>:<parent ID>`, which `wp_postmeta`'s `meta_key` index finds, so a parent's children
    are read without reading every link on the site; the link value confirms each. `Owner::metaChanged()`, hooked on
    `added_post_meta`, `updated_post_meta` and `deleted_post_meta`, keeps it equal to `_flux_importer_parent` however
    that changes (a write, a rollback's restore, a deletion). The child step's act stage checks the budget after each
    parent, as the count stage does.
16. **Crash repair.** EmDash #181's I4 (a dead step's cascade rows overwritten) can't happen here: every decide is saved
    at once, and `repairCascade()` raises `next` past every row a lost save left. A test kills a step's saves in the
    middle of a cascade and checks every seq is distinct and the rollback restores every child.
17. **Minors.** The cascade passes over children the first pass read under another parent; the act stage removes no
    more than the count found (`missing_over_count`); a dry run plans a refused map's rows ("…so a real run would leave
    them alone"); `parentsReading()` matches the map as a key; rollback hooks of children carry `parent_id`; a
    rollback's gone child counts `unchanged`; Preview and the rollback log number no missing-phase row; an empty
    `WP_Error` message falls back to WordPress's sentence.

## 4. Interfaces

- `Template::children()`, `child(string $name)`, `childMap()`, `parentField()`.
- `TemplateEngine::children(Template, array $record)`, `mapsRead()`, `MAX_CHILDREN = 1000`.
- `CompiledExpression::evaluate(mixed $input, ?array $bindings = null)`, `readsParent()`.
- `RecordRow` gains `childMap`, `parentKey`, `children`; `RecordRow::childCounter()`.
- `JobRunner::slots(array $job)`, `Missing::block(array $job)`, `Missing::linkedChildren()`.
- `ChildMissing` (new): `start()`, `run()`, `settle()`, `removingMaps()`, `cascadeMaps()`, `milder()`,
  `emptyMapWarning()`, `settles()`.
- `Owner::META_PARENT`, `parentLink()`, `linkedParent()`.
- The job's REST view gains `childSlots` when it is more than 1; record rows gain `childMap` and `parentKey`.
- Hooks: `context.parent_id` on a child's `flux_importer_record_written` and `flux_importer_record_removed`.

## 5. Tests

- `tests/Unit/Template/ChildCasesTest.php` and `tests/WordPress/Jobs/ChildCasesTest.php` run `children-cases.json`
  (arrays, keys, template problems; runs, refusals, locks and rollbacks against WordPress), translated to WordPress
  targets by `tests/Support/ChildCases.php`. The fixture's `block` step is a `pre_trash_post` filter returning a
  `WP_Error`, whose message the row's `missing_blocked` error carries. The `retry` case is skipped (WordPress has no injected write failure of
  that kind), as are the `jobProblems` cases that need EmDash reference fields.
- `tests/WordPress/Jobs/ChildRecordsTest.php`: the six named tests of the plan, plus C1 (the filter selects parents
  only), I1 (a blocked parent keeps its children; the cascade resumes), the rollback's order and I3.
- Unit tests for `ChildMissing`, `RecordRow`'s child counters, `Template::child`, the validator's WordPress-only
  problems, `checkSite` of child maps, `RunVerdict`, and migration 21.
- Jest: `ChildRecords.test.jsx`, `Plan.test.jsx` (child rows under their parent), `RecordCounts.test.jsx` (child
  counts), `state.test.js` (`childrenChanged`).

## 6. Not in this slice

- Re-mapping an EmDash template's child maps field by field: the Map step asks for the post type of a child map that
  has none, but its EmDash field names are kept as they are.
- Media in children beyond what a record's media does: a child's `image`/`file` mappings run through the same
  `MediaResolver`, with the same caps.
