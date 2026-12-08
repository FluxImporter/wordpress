import apiFetch from '@wordpress/api-fetch';

/**
 * What the server gave the page (`fluxImporterImports`, AssetEnqueuer): whether an AI provider is
 * set up, the upload limit, whether the site keeps a Trash (`EMPTY_TRASH_DAYS` not 0), and whether
 * ACF is active.
 *
 * @return {{aiConfigured: boolean, maxUploadBytes: number, trashOn: boolean, acf: boolean}} The data.
 */
export function pageData() {
	const data =
		( 'undefined' !== typeof window && window.fluxImporterImports ) || {};
	return {
		aiConfigured: true === data.aiConfigured || '1' === data.aiConfigured,
		maxUploadBytes: Number( data.maxUploadBytes ) || 0,
		trashOn:
			false !== data.trashOn &&
			'' !== data.trashOn &&
			'0' !== data.trashOn,
		acf: true === data.acf || '1' === data.acf,
	};
}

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

/**
 * Hands the browser a file to save, through a temporary link (EmDash's `saveBlob`).
 *
 * @param {Blob}   blob     The file's content.
 * @param {string} filename Its name.
 */
export function saveBlob( blob, filename ) {
	const url = URL.createObjectURL( blob );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = filename;
	document.body.appendChild( link );
	link.click();
	link.remove();
	// Later, as EmDash's `saveBlob`: some browsers lose a download revoked at once.
	setTimeout( () => URL.revokeObjectURL( url ), 0 );
}
