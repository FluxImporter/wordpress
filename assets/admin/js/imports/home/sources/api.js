import apiFetch from '@wordpress/api-fetch';
import { listOrNone, NAMESPACE } from '../../api.js';

/**
 * The Sources tab's list: `GET flux-importer/v1/sources`, EmDash's `sources/list`.
 *
 * @return {Promise<{items: Object[], total: number}>} The saved sources.
 */
export const listSources = () => listOrNone( 'sources' );

/**
 * The named credentials, without their values: `GET flux-importer/v1/credentials`.
 *
 * @return {Promise<{items: Object[], total: number}>} The credentials.
 */
export const listCredentials = () => listOrNone( 'credentials' );

/**
 * Saves a URL source: `POST flux-importer/v1/sources`, EmDash's `sources/create`.
 *
 * @param {{name: string, url: string, credential?: string}} source The source.
 * @return {Promise<Object>} The saved row.
 */
export const createSource = ( source ) =>
	apiFetch( {
		path: `${ NAMESPACE }/sources`,
		method: 'POST',
		data: source,
	} );
