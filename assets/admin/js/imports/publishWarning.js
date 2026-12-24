import { __ } from '@wordpress/i18n';

/**
 * The WordPress publish warning (`connectors.md` §2.18.5, D43), as the wizard and the schedule
 * dialog read it. The server adds the same warning to every job of such a source
 * (`PublishWarnings::forJob()`, which these functions mirror).
 */

/** The warning, verbatim from `connectors.md` §2.18.5. */
export const PUBLISH_WARNING = __(
	"This job publishes WordPress posts. Posts that are private, protected or drafts at the source, now or later, can be published here. Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map the status to draft).",
	'flux-importer'
);

/**
 * The source kinds whose jobs carry the warning (ruling 12-24: `shopify` and `woocommerce` join
 * in Wave 5C). Mirrors `PublishWarnings::KINDS`.
 */
export const PUBLISH_WARNING_KINDS = [ 'wordpress' ];

/**
 * The filter the wizard offers and inserts, by source kind; a kind without one has no guard to
 * offer. Mirrors `PublishWarnings::FILTERS`.
 */
export const GUARD_FILTERS = {
	wordpress: "status = 'publish' and protected = false",
};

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
