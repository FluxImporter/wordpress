import apiFetch from '@wordpress/api-fetch';
import { __ } from '@wordpress/i18n';
import { listOrNone, NAMESPACE, saveBlob } from '../../api.js';

/**
 * The Jobs tab's list: `GET flux-importer/v1/jobs`, real imports newest first (EmDash's
 * `jobs/summaries`), with the count of all of them in `total`.
 *
 * @return {Promise<{items: Object[], total: number}>} The first page.
 */
export const listJobs = () => listOrNone( 'jobs' );

/**
 * The dry runs, newest first: `GET flux-importer/v1/jobs?dryRun=1`.
 *
 * @return {Promise<{items: Object[], total: number}>} The first page.
 */
export const listDryRuns = () => listOrNone( 'jobs?dryRun=1' );

/**
 * The page of real imports after the job `cursor` (the last id shown).
 *
 * @param {number} cursor The last id shown.
 * @return {Promise<{items: Object[], hasMore: boolean, total: number}>} The page.
 */
export const moreJobs = ( cursor ) =>
	apiFetch( {
		path: `${ NAMESPACE }/jobs?cursor=${ encodeURIComponent( cursor ) }`,
	} );

/**
 * One job as `GET flux-importer/v1/jobs/{id}` reads it, with the template it ran.
 *
 * @param {number} id The job.
 * @return {Promise<Object>} The job.
 */
export const getJob = ( id ) =>
	apiFetch( { path: `${ NAMESPACE }/jobs/${ id }` } );

/**
 * A dry run: `POST flux-importer/v1/jobs`.
 *
 * @param {Object} body What to run, such as `rerunInput`'s.
 * @return {Promise<Object>} The dry run, not yet stepped.
 */
export const createDryRun = ( body ) =>
	apiFetch( { path: `${ NAMESPACE }/jobs`, method: 'POST', data: body } );

/**
 * The `POST jobs` body that dry runs an import's whole file again: its saved source's latest
 * staged file (`reuseStaged`, WordPress Task 30; EmDash's `rerunInput`), with the saved
 * template's latest revision (a re-run is how a fixed template is tried) or a one-off import's
 * own template, and the import's publish choice. Its real run is the dry run's (Run import).
 * Null for an import without a saved source.
 *
 * @param {Object} job The import, as `getJob` reads it.
 * @return {?Object} The body.
 */
export function rerunInput( job ) {
	const sourceId = 'source' === job.source?.kind ? job.source.id : null;
	if ( ! sourceId ) {
		return null;
	}
	const template =
		'' === job.templateId
			? { template: job.template }
			: { templateId: job.templateId };
	return {
		sourceId,
		reuseStaged: true,
		dryRun: true,
		...template,
		publish: job.publish,
		origin: 'wizard',
	};
}

/**
 * One step of a job: `POST flux-importer/v1/jobs/{id}/run`.
 *
 * @param {number} id The job.
 * @return {Promise<Object>} The job after the step, with `more`.
 */
export const stepJob = ( id ) =>
	apiFetch( { path: `${ NAMESPACE }/jobs/${ id }/run`, method: 'POST' } );

/**
 * The real run of a finished dry run: `POST flux-importer/v1/jobs/{id}/start`.
 *
 * @param {number} id The dry run.
 * @return {Promise<Object>} The real job.
 */
export const startJob = ( id ) =>
	apiFetch( { path: `${ NAMESPACE }/jobs/${ id }/start`, method: 'POST' } );

/**
 * Pauses, resumes or cancels a job.
 *
 * @param {number}                    id     The job.
 * @param {'pause'|'resume'|'cancel'} action What to do.
 * @return {Promise<Object>} The job after it.
 */
export const changeJob = ( id, action ) =>
	apiFetch( {
		path: `${ NAMESPACE }/jobs/${ id }/${ action }`,
		method: 'POST',
	} );

/**
 * A rollback of an import: `POST flux-importer/v1/jobs/{id}/rollback`, dry (what it would do, to
 * step to its end) or real.
 *
 * @param {number}  id     The import.
 * @param {boolean} dryRun Whether it only counts.
 * @return {Promise<Object>} The rollback job, not yet stepped.
 */
export const rollbackJob = ( id, dryRun ) =>
	apiFetch( {
		path: `${ NAMESPACE }/jobs/${ id }/rollback`,
		method: 'POST',
		data: { dryRun, origin: 'wizard' },
	} );

/**
 * A page of a job's record rows: `GET flux-importer/v1/jobs/{id}/records`.
 *
 * @param {number}  id          The job.
 * @param {Object}  query
 * @param {number}  query.after The last `seq` shown; -1 from the start.
 * @param {string}  query.show  `all`, `change`, or a status: `failed`, `conflict`, `locked` or `filtered`.
 * @param {number=} query.limit Rows in the page.
 * @return {Promise<{items: Object[], hasMore: boolean, total: number, cursor?: string}>} The page.
 */
export function listRecords( id, { after = -1, show = 'all', limit = 50 } ) {
	const params = new URLSearchParams( {
		after: String( after ),
		limit: String( limit ),
	} );
	if ( 'change' === show ) {
		params.set( 'filter', 'change' );
	} else if ( 'all' !== show ) {
		params.set( 'status', show );
	}
	return apiFetch( {
		path: `${ NAMESPACE }/jobs/${ id }/records?${ params.toString() }`,
	} );
}

/**
 * The file name a `Content-Disposition` header gives, if it gives one.
 *
 * @param {?string} header The header.
 * @return {?string} The name.
 */
function dispositionName( header ) {
	const match =
		null === header
			? null
			: /filename="([^"]+)"|filename=([^;\s]+)/i.exec( header );
	return match?.[ 1 ] ?? match?.[ 2 ] ?? null;
}

/**
 * The records in a log CSV's text: its lines ended by CRLF outside quotes, less the header. A line
 * the server never finished (no CRLF) isn't counted.
 *
 * @param {string} text The CSV.
 * @return {number} The records.
 */
export function logRows( text ) {
	let lines = 0;
	let quoted = false;
	for ( let i = 0; i < text.length; i++ ) {
		const c = text[ i ];
		if ( '"' === c ) {
			quoted = ! quoted;
		} else if ( ! quoted && '\r' === c && '\n' === text[ i + 1 ] ) {
			lines += 1;
			i += 1;
		}
	}
	return Math.max( 0, lines - 1 );
}

/** The refusal of a log that came up short of the rows the server counted. */
const CUT_OFF = () => ( {
	code: 'log_cut_off',
	message: __(
		'The log was cut off. Try again, or download one status at a time.',
		'flux-importer'
	),
} );

/**
 * Downloads a job's log (parity slice 12; EmDash's `downloadLog`): `GET flux-importer/v1/jobs/{id}/log.csv`, all its
 * records or those of `status`, read with the REST nonce and saved as the file the server names
 * (`fluximporter-<id>.csv`). The server counts the rows before it streams them (`X-Flux-Log-Rows`); a file with fewer
 * was cut off on the way (a host's time limit, say), so it is refused, not saved. More is fine: a running job adds
 * rows. A refusal rejects with `{ code, message }`.
 *
 * @param {number}  id       The job.
 * @param {?string} [status] Only the records of this status, such as "failed".
 * @return {Promise<void>} Settles once the file is handed to the browser.
 */
export async function downloadLog( id, status ) {
	const query = status ? `?status=${ encodeURIComponent( status ) }` : '';
	let response;
	try {
		response = await apiFetch( {
			path: `${ NAMESPACE }/jobs/${ id }/log.csv${ query }`,
			parse: false,
		} );
	} catch ( error ) {
		// Unparsed, apiFetch rejects with the response itself.
		if ( 'function' === typeof error?.json ) {
			throw await error.json().catch( () => ( {} ) );
		}
		throw error;
	}
	const text = await response.text();
	const counted = response.headers.get( 'x-flux-log-rows' );
	if (
		null !== counted &&
		/^\d+$/.test( counted ) &&
		logRows( text ) < Number( counted )
	) {
		throw CUT_OFF();
	}
	const name =
		dispositionName( response.headers.get( 'content-disposition' ) ) ??
		`fluximporter-${ id }.csv`;
	saveBlob( new Blob( [ text ], { type: 'text/csv;charset=utf-8' } ), name );
}
