jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import {
	fetchSource,
	FETCH_STEPS_MAX,
	FETCH_WAIT_MAX_SECONDS,
} from '../api.js';

/** A step that found another request refreshing the credential (`connectors.md` §10.5). */
const WAITING = {
	done: false,
	step: 1,
	bytes: 0,
	retryAt: 1796126402.5,
	retryAfter: 2,
};
const DONE = { done: true, step: 2, changed: true, stagedId: 'a' };

/**
 * Lets the pending promises run, then moves the fake clock by `ms`.
 *
 * @param {number} ms Milliseconds.
 */
async function advance( ms ) {
	await Promise.resolve();
	await Promise.resolve();
	jest.advanceTimersByTime( ms );
	await Promise.resolve();
	await Promise.resolve();
}

beforeEach( () => {
	jest.useFakeTimers();
	apiFetch.mockReset();
} );

afterEach( () => {
	jest.useRealTimers();
} );

describe( 'fetchSource', () => {
	it( 'waits retryAfter seconds, not retryAt, before the next step', async () => {
		apiFetch.mockResolvedValueOnce( WAITING ).mockResolvedValueOnce( DONE );

		const done = fetchSource( 's1' );
		await advance( 0 );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		// retryAfter is seconds from now: 1,999 ms is too soon.
		await advance( 1999 );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		await advance( 1 );
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );

		await expect( done ).resolves.toEqual( DONE );
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/flux-importer/v1/sources/s1/fetch',
			method: 'POST',
		} );
	} );

	it( 'does not count waiting steps toward the step limit', async () => {
		// A whole lock life (90 s) of 2 s waits, then the step limit's worth of real steps.
		const waits = 45;
		for ( let i = 0; i < waits; i++ ) {
			apiFetch.mockResolvedValueOnce( WAITING );
		}
		for ( let i = 0; i < FETCH_STEPS_MAX - 1; i++ ) {
			apiFetch.mockResolvedValueOnce( { done: false, step: i } );
		}
		apiFetch.mockResolvedValueOnce( DONE );

		const done = fetchSource( 's1' );
		for ( let i = 0; i < waits; i++ ) {
			await advance( 2000 );
		}

		await expect( done ).resolves.toEqual( DONE );
		expect( apiFetch ).toHaveBeenCalledTimes( waits + FETCH_STEPS_MAX );
	} );

	it( 'gives up once the waits pass their limit', async () => {
		apiFetch.mockResolvedValue( WAITING );

		const done = fetchSource( 's1' );
		const failed = expect( done ).rejects.toMatchObject( {
			code: 'fetch_unfinished',
		} );
		for ( let i = 0; i <= FETCH_WAIT_MAX_SECONDS / 2; i++ ) {
			await advance( 2000 );
		}

		await failed;
		expect( apiFetch.mock.calls.length ).toBe(
			FETCH_WAIT_MAX_SECONDS / 2 + 1
		);
	} );

	it( 'stops waiting when the caller stops', async () => {
		apiFetch.mockResolvedValueOnce( WAITING );
		let going = true;

		const done = fetchSource(
			's1',
			() => {
				going = false;
			},
			() => going
		);

		await expect( done ).resolves.toEqual( WAITING );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
	} );
} );
