# Templates from the EmDash reference page

The JSON examples of <https://www.fluximporter.com/emdash/reference/template-format/> (fluximporter-site `0e9ffa1`,
`src/content/docs/emdash/reference/template-format.md`). An example that is a fragment (one field, `taxonomies`,
`rules`, ...) is placed in the smallest template that holds it. The translation example's `locale` is `en-gb`,
because a template's `translationOf.locale` must differ from its `locale`. The template file example isn't a template
(its `"…"` key stands for the rest) and is left out. `TemplateValidatorTest` checks that every file here validates.
