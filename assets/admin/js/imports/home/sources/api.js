import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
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
 * The source kinds besides URL, with their forms, and the add-ons' setup options:
 * `GET flux-importer/v1/sources/kinds` (EmDash's `sources/kinds`, plus `setups`). A site without
 * the route lists none.
 *
 * @return {Promise<{kinds: Object[], setups: Object[]}>} `kinds` `[{kind, label, form}]` and
 *                                                       `setups` `[{id, label, form, endpoint}]`.
 */
export async function listKindsAndSetups() {
	try {
		const answer = await apiFetch( {
			path: `${ NAMESPACE }/sources/kinds`,
		} );
		if ( ! Array.isArray( answer?.kinds ) ) {
			throw { code: 'invalid_answer', message: 'Not a list of kinds.' };
		}
		return {
			kinds: answer.kinds,
			setups: Array.isArray( answer.setups ) ? answer.setups : [],
		};
	} catch ( error ) {
		if ( 'rest_no_route' === error?.code ) {
			return { kinds: [], setups: [] };
		}
		throw error;
	}
}

/**
 * The source kinds besides URL, with their forms (`listKindsAndSetups()`'s `kinds`).
 *
 * @return {Promise<Object[]>} `[{kind, label, form}]`.
 */
export const listKinds = async () => ( await listKindsAndSetups() ).kinds;

/**
 * Runs an add-on's setup: `POST` to its endpoint with the source's name and the form's values.
 *
 * @param {string} endpoint The setup's REST route (`flux-importer-pro/v1/relay/setup`).
 * @param {Object} body     `{name, values}`.
 * @return {Promise<{source: Object, message?: string}>} The source it saved.
 */
export const runSetup = ( endpoint, body ) =>
	apiFetch( { path: `/${ endpoint }`, method: 'POST', data: body } );

/** The most items a picker route answers (`connectors.md` §2.8). */
export const PICK_MAX = 1000;

/**
 * Asks a choice field's picker route for its items (`connectors.md` §2.8, EmDash `api.pick`): a
 * `POST` with the form's non-secret fields so far, the saved secrets by credential name and the
 * secrets typed. WordPress's REST nonce goes with it, as with every apiFetch call.
 *
 * @param {string}      route    The REST route (`flux-importer-pro/v1/airtable/bases`).
 * @param {Object}      data     `{config, credentials?, secrets}`.
 * @param {AbortSignal} [signal] Aborts the request once a newer one replaces it.
 * @return {Promise<{items: Object[], notice?: string}>} `items` `[{value, label}]`.
 */
export async function pick( route, data, signal = undefined ) {
	const answer = await apiFetch( {
		path: route,
		method: 'POST',
		data,
		...( signal ? { signal } : {} ),
	} );
	const items = answer?.items;
	const fits =
		Array.isArray( items ) &&
		items.length <= PICK_MAX &&
		items.every(
			( item ) =>
				( 'string' === typeof item?.value ||
					Number.isFinite( item?.value ) ) &&
				'string' === typeof item?.label
		);
	if ( ! fits ) {
		throw {
			code: 'invalid_answer',
			message: __(
				'The choices could not be read from the answer.',
				'flux-importer'
			),
		};
	}
	return {
		items,
		...( 'string' === typeof answer.notice
			? { notice: answer.notice }
			: {} ),
	};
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
 * Adds or replaces a credential: `PUT credentials/{name}` with `{header, value}` (a header a URL
 * source sends) or `{kind: "secret", value}`. Write-only: the answer has no value.
 *
 * @param {string} name The credential's name.
 * @param {Object} body `{header, value}` or `{kind: 'secret', value}`.
 * @return {Promise<Object>} The credential, without its value.
 */
export const setCredential = ( name, body ) =>
	apiFetch( {
		path: `${ NAMESPACE }/credentials/${ encodeURIComponent( name ) }`,
		method: 'PUT',
		data: body,
	} );

/**
 * Deletes a credential: `DELETE credentials/{name}`. The route refuses one a source still uses
 * (`credential_in_use`) unless `force` is set, which the Sources tab sets once it has named them.
 *
 * @param {string}  name    The credential's name.
 * @param {boolean} [force] Delete it though sources use it.
 * @return {Promise<Object>} The answer.
 */
export const deleteCredential = ( name, force = false ) =>
	apiFetch( {
		path: `${ NAMESPACE }/credentials/${ encodeURIComponent( name ) }${
			force ? '?force=true' : ''
		}`,
		method: 'DELETE',
	} );
