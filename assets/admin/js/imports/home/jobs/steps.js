import { stepJob } from './api.js';

/**
 * How long to wait before asking again while another process holds the job (`busy`): one
 * second, then twice as long each time, at most eight.
 */
export const BUSY_DELAYS_MS = [ 1000, 2000, 4000, 8000 ];

/** After this many `busy` answers in a row, the page leaves the job to the process running it. */
export const BUSY_LIMIT = 10;

const pause = ( ms ) => new Promise( ( resolve ) => setTimeout( resolve, ms ) );

/**
 * Steps a job (`POST jobs/{id}/run`) until it has no more work. A step that did nothing because
 * another process holds the job answers `busy`: the next one waits (`BUSY_DELAYS_MS`), and after
 * `BUSY_LIMIT` of them in a row the page stops asking.
 *
 * @param {number}   id                The job.
 * @param {Object}   options
 * @param {Function} options.keepGoing Whether to go on; checked before and after every step.
 * @param {Function} options.onStep    Called with each step's answer.
 * @return {Promise<{job: ?Object, elsewhere: boolean, stopped: boolean}>} The last answer; whether
 *     another process kept the job; whether `keepGoing` stopped it.
 */
export async function stepToEnd( id, { keepGoing, onStep } ) {
	let job = null;
	let busy = 0;
	while ( keepGoing() ) {
		job = await stepJob( id );
		if ( ! keepGoing() ) {
			break;
		}
		onStep( job );
		if ( ! job.more ) {
			return { job, elsewhere: false, stopped: false };
		}
		if ( ! job.busy ) {
			busy = 0;
			continue;
		}
		busy += 1;
		if ( busy >= BUSY_LIMIT ) {
			return { job, elsewhere: true, stopped: false };
		}
		await pause(
			BUSY_DELAYS_MS[ Math.min( busy, BUSY_DELAYS_MS.length ) - 1 ]
		);
	}
	return { job, elsewhere: false, stopped: true };
}
