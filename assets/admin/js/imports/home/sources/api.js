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
 * The named credentials, without their values: `GET flux-importer/v1/credentials`. With Flux
 * Importer Pro's OAuth protocol registered, `oauth` is `{profiles, redirectUri}`: the profiles
 * each OAuth kind offers, and the redirect URL to register with a provider.
 *
 * @return {Promise<{items: Object[], total: number, oauth?: Object}>} The credentials.
 */
export async function listCredentials() {
	let answer;
	try {
		answer = await apiFetch( { path: `${ NAMESPACE }/credentials` } );
	} catch ( error ) {
		if ( 'rest_no_route' === error?.code ) {
			return { items: [], total: 0 };
		}
		throw error;
	}
	if ( ! Array.isArray( answer?.items ) ) {
		throw { code: 'invalid_answer', message: 'Not a list.' };
	}
	const oauth = answer.oauth;
	return {
		items: answer.items,
		total: Number.isInteger( answer.total )
			? answer.total
			: answer.items.length,
		...( oauth &&
		'object' === typeof oauth &&
		'string' === typeof oauth.redirectUri
			? { oauth }
			: {} ),
	};
}

/** Where a tab keeps a sign-in it started, by state (`connectors.md` §10.3 step 1). */
export const OAUTH_SESSION_PREFIX = 'fluximporter.oauth.';

/**
 * Starts an OAuth sign-in for a credential (`POST oauth/start`), keeps `{state, tabSecret}` in
 * this tab's `sessionStorage`, and sends the window to the provider. Only the tab that started a
 * sign-in can complete it: a callback link opened anywhere else finds no entry.
 *
 * @param {string} name The credential.
 * @return {Promise<void>} Settles once the browser is on its way.
 */
export async function connectOAuth( name ) {
	const started = await apiFetch( {
		path: `${ NAMESPACE }/oauth/start`,
		method: 'POST',
		data: { credential: name },
	} );
	window.sessionStorage.setItem(
		OAUTH_SESSION_PREFIX + started.state,
		JSON.stringify( {
			state: started.state,
			tabSecret: started.tabSecret,
			credential: name,
		} )
	);
	window.location.assign( started.authorizeUrl );
}

/**
 * Completes a sign-in this tab started (`POST oauth/complete`).
 *
 * @param {string} state     The sign-in's state.
 * @param {string} tabSecret The secret this tab kept.
 * @return {Promise<{result: string, message?: string}>} The result (`connectors.md` §10.8).
 */
export const completeOAuth = ( state, tabSecret ) =>
	apiFetch( {
		path: `${ NAMESPACE }/oauth/complete`,
		method: 'POST',
		data: { state, tabSecret },
	} );

/**
 * Disconnects a sign-in (`POST oauth/disconnect`): its tokens are deleted, after Google's are
 * revoked.
 *
 * @param {string} name The credential.
 * @return {Promise<Object>} `{disconnected, revoke?}`: `revoke` as a delete answers it, for a
 *                           connected sign-in.
 */
export const disconnectOAuth = ( name ) =>
	apiFetch( {
		path: `${ NAMESPACE }/oauth/disconnect`,
		method: 'POST',
		data: { credential: name },
	} );

/**
 * Uploads a provider `file` field's file (`POST sources/files`, multipart, `connectors.md` §2.8):
 * the server stages it in the plugin's protected folder and answers the value the config holds.
 *
 * @param {string} kind  The provider's kind.
 * @param {string} field The file field's name.
 * @param {File}   file  The file chosen.
 * @return {Promise<{uploadId: string, name: string, bytes: number, sha256: string}>} The value.
 */
export async function uploadProviderFile( kind, field, file ) {
	const body = new window.FormData();
	body.append( 'kind', kind );
	body.append( 'field', field );
	body.append( 'file', file );
	const answer = await apiFetch( {
		path: `${ NAMESPACE }/sources/files`,
		method: 'POST',
		body,
	} );
	if (
		'string' !== typeof answer?.uploadId ||
		'string' !== typeof answer?.name ||
		! Number.isInteger( answer?.bytes ) ||
		'string' !== typeof answer?.sha256
	) {
		throw {
			code: 'invalid_answer',
			message: __( 'The upload could not be read.', 'flux-importer' ),
		};
	}
	return {
		uploadId: answer.uploadId,
		name: answer.name,
		bytes: answer.bytes,
		sha256: answer.sha256,
	};
}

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
 * source sends), `{kind: "secret", value}`, or an OAuth credential's `{kind, fields,
 * clientSecret?}` (a blank client secret keeps the saved one). Write-only: the answer has no
 * value.
 *
 * @param {string} name The credential's name.
 * @param {Object} body The credential.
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
