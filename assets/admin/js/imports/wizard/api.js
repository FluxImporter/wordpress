import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { listOrNone, NAMESPACE, pageData } from '../api.js';

/**
 * The routes the wizard calls. Core's `wp.apiFetch` carries the REST root and nonce. Older routes
 * answer `{ success, data }`; `unwrap` reads both shapes.
 */

const call = ( path, options = {} ) =>
	apiFetch( { path: `${ NAMESPACE }/${ path }`, ...options } );

const unwrap = ( answer ) =>
	answer && true === answer.success && 'data' in answer
		? answer.data
		: answer;

export { pageData };

/**
 * Uploads a file: `POST files` (multipart).
 *
 * @param {File} file The file.
 * @return {Promise<Object>} The stored file's row (`id`, `name`, `size`).
 */
export async function uploadFile( file ) {
	const body = new window.FormData();
	body.append( 'file', file );
	return unwrap( await call( 'files', { method: 'POST', body } ) );
}

/**
 * A sample of the data: `POST sample`.
 *
 * @param {Object}  query
 * @param {Object}  query.source      The wizard's source (`kind`, `id`).
 * @param {Object}  query.sourceBlock The template's `source` block.
 * @param {string=} query.delimiter   The CSV delimiter.
 * @return {Promise<{columns: Object[], records: Object[], more: boolean}>} The sample.
 */
export function readSample( { source, sourceBlock, delimiter } ) {
	return call( 'sample', {
		method: 'POST',
		data: {
			...( 'saved' === source.kind
				? { sourceId: source.id }
				: { fileId: source.id } ),
			source: sourceBlock,
			...( delimiter ? { delimiter } : {} ),
		},
	} );
}

export const listTemplates = () => listOrNone( 'templates' );

/**
 * The presets an add-on offers (`GET presets`); none when no add-on offers any (`NO_PRESETS`).
 *
 * @param {?string} sourceKind The data's source kind (`url`, `upload` or a provider's), to list
 *                             only the presets offered for it, or null for every preset.
 * @return {Promise<Object[]>} `{ id, label, description, variants }` each.
 */
export async function listPresets( sourceKind = null ) {
	try {
		const answer = await call(
			null === sourceKind
				? 'presets'
				: `presets?sourceKind=${ encodeURIComponent( sourceKind ) }`
		);
		return Array.isArray( answer?.items ) ? answer.items : [];
	} catch ( e ) {
		if ( 'NO_PRESETS' === e?.code || 'rest_no_route' === e?.code ) {
			return [];
		}
		throw e;
	}
}

/**
 * Applies a preset to the chosen data (`POST presets/apply`): without a post type, the variant the
 * data matches and its `source` block; with one, also the template and the roles left unmatched.
 *
 * @param {Object}  query
 * @param {string}  query.preset   The preset's id.
 * @param {Object}  query.source   The wizard's source (`kind`, `id`).
 * @param {string=} query.postType The post type to map onto.
 * @return {Promise<Object>} `{ preset, variant, source, template?, unmatched?, roles? }`: `unmatched`
 *                           names the roles left out, `roles` gives each one's label and mapping.
 */
export const applyPreset = ( { preset, source, postType } ) =>
	call( 'presets/apply', {
		method: 'POST',
		data: {
			preset,
			...( 'saved' === source.kind
				? { sourceId: source.id }
				: { fileId: source.id } ),
			...( postType ? { postType } : {} ),
		},
	} );
export const getTemplate = ( id ) =>
	call( `templates/${ encodeURIComponent( id ) }` );
export const listSources = () => listOrNone( 'sources' );
export const listCredentials = () => listOrNone( 'credentials' );

export const postTypes = async () =>
	unwrap( await call( 'destinations/post-types' ) ) ?? [];
export const taxonomies = async () =>
	unwrap( await call( 'destinations/taxonomies' ) ) ?? [];

/**
 * A page of block layouts: `GET layouts` (parity slice 10).
 *
 * @param {?string} cursor The page after this one, or null for the first.
 * @return {Promise<{items: Object[], hasMore: boolean, cursor?: string}>} The page.
 */
export const listLayouts = ( cursor = null ) =>
	call(
		`layouts?limit=100${
			cursor ? `&cursor=${ encodeURIComponent( cursor ) }` : ''
		}`
	);

/**
 * Saves a new template: `POST templates`.
 *
 * @param {string}  name           The name.
 * @param {Object}  template       The template.
 * @param {Object=} publishWarning What the WordPress publish warning keeps beside it.
 * @return {Promise<Object>} `{ template, check }`.
 */
export const createTemplate = ( name, template, publishWarning = undefined ) =>
	call( 'templates', {
		method: 'POST',
		data: {
			name,
			template,
			...( publishWarning ? { publishWarning } : {} ),
		},
	} );

/**
 * Saves a template's new revision: `PATCH templates/{id}`.
 *
 * @param {string}  id             The template.
 * @param {number}  revision       The revision read.
 * @param {Object}  template       The template.
 * @param {Object=} publishWarning What the WordPress publish warning keeps beside it.
 * @return {Promise<Object>} `{ template, check }`.
 */
export const updateTemplate = (
	id,
	revision,
	template,
	publishWarning = undefined
) =>
	call( `templates/${ encodeURIComponent( id ) }`, {
		method: 'PATCH',
		data: {
			revision,
			template,
			...( publishWarning ? { publishWarning } : {} ),
		},
	} );

/**
 * Saves the WordPress publish warning's dismissal alone for a saved template (`PATCH
 * templates/{id}` with `revision` and `publishWarning` only), for a template the run doesn't
 * save.
 *
 * @param {string} id       The template.
 * @param {number} revision The revision read.
 * @return {Promise<Object>} `{ template, check }`; the template at its next revision.
 */
export const dismissPublishWarning = ( id, revision ) =>
	call( `templates/${ encodeURIComponent( id ) }`, {
		method: 'PATCH',
		data: { revision, publishWarning: { dismissed: true } },
	} );

/**
 * A dry run: `POST jobs`.
 *
 * @param {Object} body The job's body.
 * @return {Promise<Object>} The dry run.
 */
export const createDryRun = ( body ) =>
	call( 'jobs', { method: 'POST', data: body } );

/**
 * A saved URL source: `POST sources`.
 *
 * @param {Object} body `{ name, url, credential? }`.
 * @return {Promise<Object>} The source.
 */
export const createSource = ( body ) =>
	call( 'sources', { method: 'POST', data: body } );

/**
 * Changes a saved source: `PATCH sources/{id}`, here its CSV delimiter (null for a comma).
 *
 * @param {string} id    The source.
 * @param {Object} patch The fields to change.
 * @return {Promise<Object>} The source.
 */
export const updateSource = ( id, patch ) =>
	call( `sources/${ encodeURIComponent( id ) }`, {
		method: 'PATCH',
		data: patch,
	} );

/** The most fetch steps one call makes (a paged fetch may take one per page, at most 1,000 pages). */
export const FETCH_STEPS_MAX = 2000;

/**
 * The longest a fetch waits, in all, on another request's OAuth refresh: past the refresh lock's
 * 90 s life, so a normal wait, even on a holder that died, never ends the fetch early.
 */
export const FETCH_WAIT_MAX_SECONDS = 180;

/**
 * Waits `seconds`.
 *
 * @param {number} seconds How long.
 * @return {Promise<void>} Settles after it.
 */
const pause = ( seconds ) =>
	new Promise( ( resolve ) => setTimeout( resolve, seconds * 1000 ) );

/**
 * Fetches a saved source to its end, one step at a time: `POST sources/{id}/fetch`. With a
 * `source` block that pages, every page is fetched as one feed (WordPress Task 28).
 *
 * A step that finds another request refreshing the source's OAuth sign-in answers `retryAfter`,
 * in seconds from now (`connectors.md` §10.5): the next step waits that long. Such steps end on a
 * wait, not on the step limit: they don't count toward `FETCH_STEPS_MAX`, and their waits stop at
 * `FETCH_WAIT_MAX_SECONDS` in all.
 *
 * @param {string}   id          The source.
 * @param {Function} onStep      Called with each step's answer.
 * @param {Function} goingOn     Whether to go on.
 * @param {?Object}  sourceBlock The template's `source` block, or null for page 1 only.
 * @return {Promise<Object>} The last step's answer.
 */
export async function fetchSource(
	id,
	onStep = () => {},
	goingOn = () => true,
	sourceBlock = null
) {
	const unfinished = () => ( {
		code: 'fetch_unfinished',
		message: __( 'The fetch did not finish. Try again.', 'flux-importer' ),
	} );
	let step;
	let steps = 0;
	let waited = 0;
	do {
		// The server ends a fetch after 120 s; this only stops a loop on an answer that never says done.
		if ( steps >= FETCH_STEPS_MAX ) {
			throw unfinished();
		}
		step = await call( `sources/${ encodeURIComponent( id ) }/fetch`, {
			method: 'POST',
			...( sourceBlock ? { data: { source: sourceBlock } } : {} ),
		} );
		onStep( step );
		const wait = Number( step?.retryAfter );
		if ( step.done || ! Number.isFinite( wait ) ) {
			steps++;
			continue;
		}
		if ( waited >= FETCH_WAIT_MAX_SECONDS ) {
			throw unfinished();
		}
		// At most 10 s at a time: the server asks for 2 s.
		const seconds = Math.min( Math.max( wait, 0 ), 10 );
		waited += Math.max( seconds, 1 );
		if ( goingOn() ) {
			await pause( seconds );
		}
	} while ( ! step.done && goingOn() );
	return step;
}

/**
 * Asks the AI provider for a mapping (`ai/suggest-mappings`).
 *
 * @param {Object} body The request.
 * @return {Promise<Object>} The suggestion.
 */
export const suggestMappings = async ( body ) =>
	unwrap(
		await call( 'ai/suggest-mappings', { method: 'POST', data: body } )
	);

/**
 * Asks the AI provider what the records are (`ai/detect-setup`), from the sampled records.
 *
 * @param {Object[]} records   The sampled records.
 * @param {boolean}  pathIsSet Whether a records path already picked them out.
 * @return {Promise<Object>} The proposal.
 */
export const detectSetup = async ( records, pathIsSet = false ) =>
	unwrap(
		await call( 'ai/detect-setup', {
			method: 'POST',
			data: { sample_records: records, record_path_set: pathIsSet },
		} )
	);
