import apiFetch from '@wordpress/api-fetch';

/** The plugin's REST namespace. Core's `wp.apiFetch` already carries the root URL and nonce. */
export const NAMESPACE = '/flux-importer/v1';

/**
 * Reads a list route. A route that does not exist yet (`404 rest_no_route`) is an empty
 * list: each tab's route lands with its own slice, and until then the tab is empty, not
 * broken. Any other failure rejects with apiFetch's error object.
 *
 * @param {string} route The route after the namespace ("jobs").
 * @return {Promise<Object[]>} The rows.
 */
export async function listOrNone( route ) {
	let rows;
	try {
		rows = await apiFetch( { path: `${ NAMESPACE }/${ route }` } );
	} catch ( error ) {
		if ( 'rest_no_route' === error?.code ) {
			return [];
		}
		throw error;
	}
	if ( ! Array.isArray( rows ) ) {
		throw { code: 'invalid_answer', message: 'Not a list.' };
	}
	return rows;
}
