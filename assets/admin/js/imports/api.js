import apiFetch from '@wordpress/api-fetch';

/** The plugin's REST namespace. Core's `wp.apiFetch` already carries the root URL and nonce. */
export const NAMESPACE = '/flux-importer/v1';

/**
 * Reads a list route, answered in EmDash's paged shape `{ items, hasMore, cursor?, total? }`
 * (Ruling 9). The count is `total` when the answer gives one, else the page's length. A
 * route that does not exist yet (`404 rest_no_route`) is an empty list: each tab's route
 * lands with its own slice, and until then the tab is empty, not broken. Any other failure
 * rejects with apiFetch's error object.
 *
 * @param {string} route The route after the namespace ("jobs").
 * @return {Promise<{items: Object[], total: number}>} The page's rows and the count.
 */
export async function listOrNone( route ) {
	let answer;
	try {
		answer = await apiFetch( { path: `${ NAMESPACE }/${ route }` } );
	} catch ( error ) {
		if ( 'rest_no_route' === error?.code ) {
			return { items: [], total: 0 };
		}
		throw error;
	}
	if ( ! Array.isArray( answer?.items ) ) {
		throw { code: 'invalid_answer', message: 'Not a list.' };
	}
	const total = Number.isInteger( answer.total )
		? answer.total
		: answer.items.length;
	return { items: answer.items, total };
}
