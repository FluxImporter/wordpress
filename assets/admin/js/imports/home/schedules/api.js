import apiFetch from '@wordpress/api-fetch';
import { listOrNone, NAMESPACE } from '../../api.js';

/**
 * The Schedules tab's list: `GET flux-importer/v1/schedules`, EmDash's `schedules/list`.
 *
 * @return {Promise<{items: Object[], total: number}>} The schedules.
 */
export const listSchedules = () => listOrNone( 'schedules' );

/**
 * One schedule as it is now: `GET flux-importer/v1/schedules/{id}`.
 *
 * @param {string} id The schedule.
 * @return {Promise<{schedule: Object}>} The schedule.
 */
export const getSchedule = ( id ) =>
	apiFetch( {
		path: `${ NAMESPACE }/schedules/${ encodeURIComponent( id ) }`,
	} );

/**
 * Saves a new schedule: `POST flux-importer/v1/schedules`, EmDash's `schedules/create`.
 *
 * @param {Object} input The schedule.
 * @return {Promise<{schedule: Object}>} The saved schedule.
 */
export const createSchedule = ( input ) =>
	apiFetch( {
		path: `${ NAMESPACE }/schedules`,
		method: 'POST',
		data: input,
	} );

/**
 * Changes a schedule at `revision`: `PATCH flux-importer/v1/schedules/{id}`.
 *
 * @param {string} id    The schedule.
 * @param {Object} patch What changes, with `revision`.
 * @return {Promise<{schedule: Object}>} The schedule as it is now.
 */
export const updateSchedule = ( id, patch ) =>
	apiFetch( {
		path: `${ NAMESPACE }/schedules/${ encodeURIComponent( id ) }`,
		method: 'PATCH',
		data: patch,
	} );

/**
 * Deletes a schedule at `revision`.
 *
 * @param {string} id       The schedule.
 * @param {number} revision The revision read.
 * @return {Promise<{deleted: boolean}>} The answer.
 */
export const deleteSchedule = ( id, revision ) =>
	apiFetch( {
		path: `${ NAMESPACE }/schedules/${ encodeURIComponent(
			id
		) }?revision=${ revision }`,
		method: 'DELETE',
	} );

/**
 * Run now: marks the schedule due and asks WP-Cron for a tick at once.
 *
 * @param {string} id The schedule.
 * @return {Promise<{schedule: Object}>} The schedule, due.
 */
export const runSchedule = ( id ) =>
	apiFetch( {
		path: `${ NAMESPACE }/schedules/${ encodeURIComponent( id ) }/run`,
		method: 'POST',
	} );

/**
 * The run log: `GET flux-importer/v1/schedules/{id}/runs`, the schedule's last runs (newest
 * first, each with who was emailed) and its emails about launches that made no job.
 *
 * @param {string} id The schedule.
 * @return {Promise<{runs: Object[], alerts: Object[]}>} The runs and the alerts.
 */
export const getScheduleRuns = ( id ) =>
	apiFetch( {
		path: `${ NAMESPACE }/schedules/${ encodeURIComponent( id ) }/runs`,
	} );

/**
 * Makes (or rotates) the schedule's push trigger token: `POST schedules/{id}/trigger-token`.
 * The token is answered once, with the trigger's URL; only its hash is kept.
 *
 * @param {string} id The schedule.
 * @return {Promise<{token: string, url: string}>} The new token and the URL.
 */
export const createTriggerToken = ( id ) =>
	apiFetch( {
		path: `${ NAMESPACE }/schedules/${ encodeURIComponent(
			id
		) }/trigger-token`,
		method: 'POST',
	} );

/**
 * Revokes the schedule's push trigger token: every trigger then answers 401.
 *
 * @param {string} id The schedule.
 * @return {Promise<{revoked: boolean}>} The answer.
 */
export const revokeTriggerToken = ( id ) =>
	apiFetch( {
		path: `${ NAMESPACE }/schedules/${ encodeURIComponent(
			id
		) }/trigger-token`,
		method: 'DELETE',
	} );
