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
 * The source kinds besides URL, with their forms: `GET flux-importer/v1/sources/kinds`, EmDash's
 * `sources/kinds`. A site without the route lists none.
 *
 * @return {Promise<Object[]>} `[{kind, label, form}]`.
 */
export async function listKinds() {
	try {
		const answer = await apiFetch( {
			path: `${ NAMESPACE }/sources/kinds`,
		} );
		if ( ! Array.isArray( answer?.kinds ) ) {
			throw { code: 'invalid_answer', message: 'Not a list of kinds.' };
		}
		return answer.kinds;
	} catch ( error ) {
		if ( 'rest_no_route' === error?.code ) {
			return [];
		}
		throw error;
	}
}

/**
 * Saves a source: `POST flux-importer/v1/sources`, EmDash's `sources/create`.
 *
 * @param {Object} source `{name, url, credential?}`, or `{name, kind, config}`.
 * @return {Promise<Object>} The saved row.
 */
export const createSource = ( source ) =>
	apiFetch( {
		path: `${ NAMESPACE }/sources`,
		method: 'POST',
		data: source,
	} );

/**
 * Changes a source: `PATCH flux-importer/v1/sources/{id}`, EmDash's `sources/update`.
 *
 * @param {string} id    The source.
 * @param {Object} patch The fields to change.
 * @return {Promise<Object>} The saved row.
 */
export const updateSource = ( id, patch ) =>
	apiFetch( {
		path: `${ NAMESPACE }/sources/${ encodeURIComponent( id ) }`,
		method: 'PATCH',
		data: patch,
	} );

/**
 * Saves a provider's secret as a `secret` credential: `PUT credentials/{name}`. Write-only: no
 * route returns it.
 *
 * @param {string} name  The credential's name.
 * @param {string} value The secret.
 * @return {Promise<Object>} The credential, without its value.
 */
export const setSecret = ( name, value ) =>
	apiFetch( {
		path: `${ NAMESPACE }/credentials/${ encodeURIComponent( name ) }`,
		method: 'PUT',
		data: { kind: 'secret', value },
	} );

/**
 * Deletes a credential: `DELETE credentials/{name}`.
 *
 * @param {string} name The credential's name.
 * @return {Promise<Object>} The answer.
 */
export const deleteCredential = ( name ) =>
	apiFetch( {
		path: `${ NAMESPACE }/credentials/${ encodeURIComponent( name ) }`,
		method: 'DELETE',
	} );

/**
 * Fetches a source now, one step at a time (`POST sources/{id}/fetch`), until it is done.
 *
 * @param {string} id The source.
 * @return {Promise<Object>} The last step's answer: `{done: true, changed, bytes, …}`.
 */
export async function fetchNow( id ) {
	let step;
	do {
		step = await apiFetch( {
			path: `${ NAMESPACE }/sources/${ encodeURIComponent( id ) }/fetch`,
			method: 'POST',
		} );
	} while ( ! step?.done );
	return step;
}
