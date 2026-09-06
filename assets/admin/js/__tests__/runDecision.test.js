import { decideNext, RUN_ACTIONS } from '../run-import/runDecision.js';

const baseContext = {
	pauseRequested: false,
	lastChunkIndex: null,
	lastOffset: null,
	totalRecords: 100,
};

describe( 'decideNext', () => {
	it( 'continues to the next chunk on running', () => {
		const decision = decideNext(
			{ status: 'running', next_chunk_index: 3, resume_offset: 0 },
			baseContext
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.CONTINUE,
			chunkIndex: 3,
			resumeOffset: 0,
			throttled: false,
			reason: null,
		} );
	} );

	it( 'halts on running when a pause was requested', () => {
		const decision = decideNext(
			{ status: 'running', next_chunk_index: 3 },
			{ ...baseContext, pauseRequested: true }
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.HALT,
			chunkIndex: 3,
			resumeOffset: 0,
		} );
	} );

	it( 'auto-continues a budget pause and reports it as throttled', () => {
		const decision = decideNext(
			{
				status: 'paused',
				reason: 'time',
				chunk_index: 2,
				resume_offset: 40,
			},
			{ ...baseContext, lastChunkIndex: 2, lastOffset: 20 }
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.CONTINUE,
			chunkIndex: 2,
			resumeOffset: 40,
			throttled: true,
			reason: 'time',
		} );
	} );

	it( 'treats a memory pause the same as a time pause', () => {
		const decision = decideNext(
			{
				status: 'paused',
				reason: 'memory',
				chunk_index: 0,
				resume_offset: 10,
			},
			baseContext
		);
		expect( decision.action ).toBe( RUN_ACTIONS.CONTINUE );
		expect( decision.reason ).toBe( 'memory' );
	} );

	it( 'halts a paused response when the user asked to pause', () => {
		const decision = decideNext(
			{
				status: 'paused',
				reason: 'time',
				chunk_index: 2,
				resume_offset: 40,
			},
			{ ...baseContext, pauseRequested: true }
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.HALT,
			chunkIndex: 2,
			resumeOffset: 40,
		} );
	} );

	it( 'aborts when a pause repeats the same chunk and offset', () => {
		const decision = decideNext(
			{
				status: 'paused',
				reason: 'time',
				chunk_index: 2,
				resume_offset: 40,
			},
			{ ...baseContext, lastChunkIndex: 2, lastOffset: 40 }
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.ABORT,
			reason: 'no_progress',
		} );
	} );

	it( 'does not abort when the same offset appears on a different chunk', () => {
		const decision = decideNext(
			{
				status: 'paused',
				reason: 'time',
				chunk_index: 3,
				resume_offset: 40,
			},
			{ ...baseContext, lastChunkIndex: 2, lastOffset: 40 }
		);
		expect( decision.action ).toBe( RUN_ACTIONS.CONTINUE );
	} );

	it( 'reports done when everything was processed', () => {
		const decision = decideNext(
			{ status: 'completed', stats: { processed: 100 } },
			baseContext
		);
		expect( decision ).toEqual( { action: RUN_ACTIONS.DONE } );
	} );

	it( 'reports done when more was processed than expected', () => {
		const decision = decideNext(
			{ status: 'completed', stats: { processed: 120 } },
			baseContext
		);
		expect( decision ).toEqual( { action: RUN_ACTIONS.DONE } );
	} );

	it( 'reports truncated when a completed run fell short', () => {
		const decision = decideNext(
			{ status: 'completed', stats: { processed: 40 } },
			baseContext
		);
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.TRUNCATED,
			processed: 40,
			total: 100,
		} );
	} );

	it( 'reports done rather than truncated for an empty source', () => {
		const decision = decideNext(
			{ status: 'completed', stats: { processed: 0 } },
			{ ...baseContext, totalRecords: 0 }
		);
		expect( decision ).toEqual( { action: RUN_ACTIONS.DONE } );
	} );

	it( 'ignores a pause request once the run has completed', () => {
		const decision = decideNext(
			{ status: 'completed', stats: { processed: 100 } },
			{ ...baseContext, pauseRequested: true }
		);
		expect( decision ).toEqual( { action: RUN_ACTIONS.DONE } );
	} );

	it( 'aborts on an unrecognized status instead of looping', () => {
		const decision = decideNext( { status: 'weird' }, baseContext );
		expect( decision ).toEqual( {
			action: RUN_ACTIONS.ABORT,
			reason: 'unknown_status',
		} );
	} );

	it( 'aborts on a missing response', () => {
		expect( decideNext( null, baseContext ).action ).toBe(
			RUN_ACTIONS.ABORT
		);
	} );

	it( 'coerces string counters from the server', () => {
		const decision = decideNext(
			{ status: 'running', next_chunk_index: '4' },
			baseContext
		);
		expect( decision.chunkIndex ).toBe( 4 );
	} );
} );
