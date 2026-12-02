import apiFetch from '@wordpress/api-fetch';
import { listOrNone, NAMESPACE } from '../../api.js';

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
 * @param {string}  query.show  `all`, `change`, `failed` or `filtered`.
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
