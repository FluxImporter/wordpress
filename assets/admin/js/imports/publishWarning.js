import { __ } from '@wordpress/i18n';

/**
 * The publish warning (`connectors.md` §2.18.5, D43, D50, D72), as the wizard and the schedule dialog
 * read it. The server adds the same warning to every job of such a source
 * (`PublishWarnings::forJob()`, which these functions mirror).
 */

/** The `wordpress` warning, verbatim from `connectors.md` §2.18.5. */
export const PUBLISH_WARNING = __(
	"This job publishes WordPress posts. Posts that are private, protected or drafts at the source, now or later, can be published here. Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map the status to draft).",
	'flux-importer'
);

/**
 * The source kinds whose jobs can carry the warning (D43; D50 adds `shopify` and `woocommerce`;
 * D72 the kinds with a draft mode, which warn only in that mode). Mirrors `PublishWarnings::KINDS`.
 */
export const PUBLISH_WARNING_KINDS = [
	'wordpress',
	'shopify',
	'woocommerce',
	'sanity',
	'strapi',
	'ghost',
	'contentful',
	'notion',
];

/**
 * Source modes that read unpublished content (D72): by kind, the config key and the values that
 * do. Mirrors `PublishWarnings::DRAFT_MODES`.
 */
export const DRAFT_MODES = {
	sanity: { key: 'perspective', values: [ 'drafts' ] },
	strapi: { key: 'status', values: [ 'draft' ] },
	ghost: { key: 'status', values: [ 'all' ] },
	contentful: { key: 'api', values: [ 'preview' ] },
	notion: { key: 'archived', values: [ true ] },
};

/** The guard key a source in a draft mode is looked up by (`guardKeyOf()`). */
export const DRAFT_MODE = 'mode:drafts';

/** The help line beside a draft-mode field of a source's form (`ProviderFields`). */
export const DRAFT_MODE_HELP = __(
	'Reading drafts? Import them as drafts: publishing puts drafts on your live site.',
	'flux-importer'
);

/** The key of a kind's guard that holds for every resource. */
const ANY_RESOURCE = '*';

/**
 * Each guard by source kind and then by the source's guard key (`guardKeyOf()`: its
 * `config.resource`, or `DRAFT_MODE`): the filter the wizard offers and inserts, the warning a job
 * carries without it (verbatim from D50 and D72), and what the guard does once it is in place. A
 * kind's resource without one (Shopify collections, WooCommerce categories) has no filter and no
 * warning. A draft mode's guard has no filter (`null`), so nothing to insert and no note: only
 * publish off or a dismissal silences it. Mirrors `PublishWarnings::GUARDS`.
 */
export const PUBLISH_GUARDS = {
	wordpress: {
		[ ANY_RESOURCE ]: {
			filter: "status = 'publish' and protected = false",
			warning: PUBLISH_WARNING,
			note: __(
				'Only posts that are public at the source are imported, and a post that later turns private, protected or a draft is unpublished.',
				'flux-importer'
			),
		},
	},
	shopify: {
		products: {
			filter: "status = 'ACTIVE'",
			warning: __(
				"This job publishes Shopify products. Products that aren't active at the source, now or later, can be published here. Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map the status to draft).",
				'flux-importer'
			),
			note: __(
				'Only products that are active at the source are imported, and a product that later stops being active is unpublished.',
				'flux-importer'
			),
		},
		articles: {
			filter: 'isPublished = true',
			warning: __(
				"This job publishes Shopify articles. Articles that are hidden at the source, now or later, can be published here. Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map the status to draft).",
				'flux-importer'
			),
			note: __(
				'Only articles that are visible at the source are imported, and an article that is later hidden is unpublished.',
				'flux-importer'
			),
		},
		pages: {
			filter: 'isPublished = true',
			warning: __(
				"This job publishes Shopify pages. Pages that are hidden at the source, now or later, can be published here. Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map the status to draft).",
				'flux-importer'
			),
			note: __(
				'Only pages that are visible at the source are imported, and a page that is later hidden is unpublished.',
				'flux-importer'
			),
		},
	},
	woocommerce: {
		products: {
			filter: "status = 'publish'",
			warning: __(
				"This job publishes WooCommerce products. Products that are private, drafts or pending at the source, now or later, can be published here. Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map the status to draft).",
				'flux-importer'
			),
			note: __(
				'Only products that are published at the source are imported, and a product that later turns private, a draft or pending is unpublished.',
				'flux-importer'
			),
		},
	},
	sanity: {
		[ DRAFT_MODE ]: {
			filter: null,
			warning: __(
				'This job publishes Sanity documents read with drafts. Drafts and unpublished changes at the source can be published here. Keep publish off, or read published documents only.',
				'flux-importer'
			),
			note: null,
		},
	},
	strapi: {
		[ DRAFT_MODE ]: {
			filter: null,
			warning: __(
				'This job publishes Strapi entries read as drafts. Drafts and unpublished changes at the source can be published here. Keep publish off, or read published entries only.',
				'flux-importer'
			),
			note: null,
		},
	},
	ghost: {
		[ DRAFT_MODE ]: {
			filter: null,
			warning: __(
				'This job publishes Ghost posts read with drafts and scheduled posts. Drafts and scheduled posts at the source can be published here. Keep publish off, or read published posts only.',
				'flux-importer'
			),
			note: null,
		},
	},
	contentful: {
		[ DRAFT_MODE ]: {
			filter: null,
			warning: __(
				'This job publishes Contentful entries read through the Preview API. Drafts and unpublished changes at the source can be published here. Keep publish off, or read entries through the Delivery API.',
				'flux-importer'
			),
			note: null,
		},
	},
	notion: {
		[ DRAFT_MODE ]: {
			filter: null,
			warning: __(
				'This job publishes Notion pages read with archived pages. Archived pages at the source can be published here. Keep publish off, or leave archived pages out.',
				'flux-importer'
			),
			note: null,
		},
	},
};

/**
 * The resource a source's config reads: its `resource` when it is text, else `products`. Mirrors
 * `PublishWarnings::resourceOf()`.
 *
 * @param {?Object} config The source's config.
 * @return {string} The resource.
 */
export function resourceOf( config ) {
	const resource =
		config && 'object' === typeof config ? config.resource : undefined;
	return 'string' === typeof resource ? resource : 'products';
}

/**
 * The key a source's guard is looked up by (D72): `DRAFT_MODE` when its config is in its kind's
 * draft mode, else its resource (`resourceOf()`). Mirrors `PublishWarnings::guardKeyOf()`.
 *
 * @param {?string} kind   The source's kind.
 * @param {?Object} config The source's config.
 * @return {string} The guard key.
 */
export function guardKeyOf( kind, config ) {
	const mode = Object.hasOwn( DRAFT_MODES, kind ?? '' )
		? DRAFT_MODES[ kind ]
		: undefined;
	if (
		mode &&
		config &&
		'object' === typeof config &&
		Object.hasOwn( config, mode.key ) &&
		mode.values.includes( config[ mode.key ] )
	) {
		return DRAFT_MODE;
	}
	return resourceOf( config );
}

/**
 * The guard of a source of `kind` with the guard key `resource` (`guardKeyOf()`), or null.
 * Mirrors `PublishWarnings::guardOf()`.
 *
 * @param {?string} kind     The source's kind.
 * @param {?string} resource The source's guard key (`guardKeyOf()`).
 * @return {?{filter: ?string, warning: string, note: ?string}} The guard.
 */
export function guardOf( kind, resource ) {
	const byResource = PUBLISH_GUARDS[ kind ];
	if ( ! byResource ) {
		return null;
	}
	return (
		byResource[ resource ?? 'products' ] ??
		byResource[ ANY_RESOURCE ] ??
		null
	);
}

/**
 * Whether `filter` carries `guard`: the guard alone, or after a filter the wizard kept
 * (`guardedFilter()`). A guard without a filter (a draft mode's) is carried by none. Mirrors
 * `PublishWarnings::carries()`, which `forJob()` calls only for a guard with a filter.
 *
 * @param {?string} filter The template's filter.
 * @param {?string} guard  The guard filter.
 * @return {boolean} Whether it does.
 */
export const carries = ( filter, guard ) =>
	'string' === typeof guard &&
	'' !== guard &&
	'string' === typeof filter &&
	( filter === guard || filter.endsWith( `) and ${ guard }` ) );

/**
 * Whether a job publishes posts: a mapped `post_status` that can give `publish` (any mapping but
 * a text constant other than `publish`), which overrides the job option; else the job option
 * `publish`, or `publishAt`.
 *
 * @param {Object}  what
 * @param {string}  [what.entity]    The template's target entity.
 * @param {?Object} [what.status]    The template's `post_status` mapping.
 * @param {boolean} what.publish     The job option.
 * @param {boolean} [what.publishAt] Whether the template schedules posts with `publishAt`.
 * @return {boolean} Whether it does.
 */
export function publishes( { entity, status, publish, publishAt = false } ) {
	if ( 'post' !== entity ) {
		return false;
	}
	if ( status && 'object' === typeof status ) {
		if ( undefined !== status.from || 'string' !== typeof status.expr ) {
			return true;
		}
		const constant = /^\s*(['"])([^'"]*)\1\s*$/.exec( status.expr );
		return null === constant || 'publish' === constant[ 2 ];
	}
	return true === publish || Boolean( publishAt );
}

/**
 * Whether a job is guarded: the template carries the filter the wizard inserted and
 * `rules.missing: { action: "unpublish" }`, and the job runs that rule.
 *
 * @param {Object}  what
 * @param {boolean} what.filterInserted Whether the template's filter is the one the wizard inserted.
 * @param {?string} what.missingAction  The template's `rules.missing.action`.
 * @param {boolean} what.runsMissing    Whether the job runs the missing-entries rule.
 * @return {boolean} Whether it is.
 */
export const guarded = ( { filterInserted, missingAction, runsMissing } ) =>
	true === filterInserted && 'unpublish' === missingAction && runsMissing;

/**
 * The filter the admin kept before a guard the wizard inserted for another kind or resource:
 * `x` of `(x) and <guard>`, `''` of the guard alone; the filter itself when it carries no known
 * guard. So a new insertion replaces that guard instead of combining with it.
 *
 * @param {?string} filter The recorded insertion, still the template's filter.
 * @return {?string} The filter without its guard.
 */
export function withoutGuard( filter ) {
	if ( 'string' !== typeof filter ) {
		return filter;
	}
	for ( const byResource of Object.values( PUBLISH_GUARDS ) ) {
		for ( const { filter: guard } of Object.values( byResource ) ) {
			// A draft mode's guard has no filter to take out.
			if ( null === guard ) {
				continue;
			}
			if ( filter === guard ) {
				return '';
			}
			const suffix = `) and ${ guard }`;
			if ( filter.startsWith( '(' ) && filter.endsWith( suffix ) ) {
				return filter.slice( 1, -suffix.length );
			}
		}
	}
	return filter;
}

/**
 * The filter the wizard inserts: the guard, combined with a filter already there so that one
 * isn't lost.
 *
 * @param {?string} old   The template's filter.
 * @param {string}  guard The kind's guard filter.
 * @return {string} The filter.
 */
export function guardedFilter( old, guard ) {
	const kept = 'string' === typeof old ? old.trim() : '';
	if ( '' === kept || kept === guard ) {
		return guard;
	}
	return `(${ kept }) and ${ guard }`;
}
