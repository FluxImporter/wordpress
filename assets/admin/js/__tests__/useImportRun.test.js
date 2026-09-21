jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
		post: jest.fn(),
	},
} ) );

import { act, renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import {
	RUN_PHASES,
	toValidationList,
	useImportRun,
} from '../run-import/hooks/useImportRun.js';

const DRAFT = { id: 'imp-1', name: 'Products', status: 'draft' };
const PUBLISHED = { id: 'imp-1', name: 'Products', status: 'published' };

/**
 * Route GET calls by path so tests do not depend on call ordering.
 *
 * @param {Object} map Path fragment to resolved value.
 */
function mockGets( map ) {
	restClient.get.mockImplementation( ( path ) => {
		if ( path.startsWith( 'importers/' ) ) {
			return Promise.resolve( map.importer );
		}
		if ( path.startsWith( 'import/active/' ) ) {
			return Promise.resolve( map.active ?? null );
		}
		return Promise.reject( {
			code: 'unexpected',
			message: path,
			status: 0,
			data: null,
		} );
	} );
}

describe( 'useImportRun — load, recovery, publish', () => {
	beforeEach( () => {
		restClient.get.mockReset();
		restClient.post.mockReset();
	} );

	it( 'reports no-importer when no id is supplied', async () => {
		const { result } = renderHook( () => useImportRun( '' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.NO_IMPORTER )
		);
		expect( restClient.get ).not.toHaveBeenCalled();
	} );

	it( 'lands on draft for an unpublished importer with no active run', async () => {
		mockGets( { importer: DRAFT } );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.DRAFT )
		);
		expect( result.current.importer.name ).toBe( 'Products' );
	} );

	it( 'lands on idle for a published importer with no active run', async () => {
		mockGets( { importer: PUBLISHED } );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.IDLE )
		);
	} );

	it( 'recovers an in-flight run with its counters and reconciliation', async () => {
		mockGets( {
			importer: PUBLISHED,
			active: {
				log_id: 12,
				status: 'paused',
				total_records: 75,
				total_chunks: 2,
				chunk_index: 1,
				resume_offset: 40,
				stats: {
					processed: 40,
					created: 30,
					updated: 10,
					reconciliation: { removed: 2, restored: 1 },
				},
				started_at: '2026-07-30 10:00:00',
			},
		} );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.RECOVERED )
		);
		expect( result.current.totalRecords ).toBe( 75 );
		expect( result.current.totalChunks ).toBe( 2 );
		expect( result.current.stats.processed ).toBe( 40 );
		expect( result.current.reconciliation ).toEqual( {
			removed: 2,
			restored: 1,
		} );
		// applyActiveRun must go through storeCursor (not a direct ref assignment) so a
		// recovered run whose first process call then fails can still offer Resume instead
		// of stranding the user with only Cancel.
		expect( result.current.canResume ).toBe( true );
	} );

	it( 'reports not-found on a 404', async () => {
		restClient.get.mockRejectedValue( {
			code: 'importer_not_found',
			message: 'Importer not found',
			status: 404,
			data: null,
		} );
		const { result } = renderHook( () => useImportRun( 'nope' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.NOT_FOUND )
		);
	} );

	it( 'reports error on a non-404 load failure', async () => {
		restClient.get.mockRejectedValue( {
			code: 'network_error',
			message: 'offline',
			status: 0,
			data: null,
		} );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.ERROR )
		);
		expect( result.current.error.message ).toBe( 'offline' );
	} );

	it( 'moves draft to idle after a successful publish', async () => {
		mockGets( { importer: DRAFT } );
		restClient.post.mockResolvedValue( { id: 'imp-1' } );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.DRAFT )
		);

		await act( async () => {
			await result.current.publish();
		} );

		expect( restClient.post ).toHaveBeenCalledWith(
			'importers/imp-1/publish'
		);
		expect( result.current.phase ).toBe( RUN_PHASES.IDLE );
		expect( result.current.importer.status ).toBe( 'published' );
	} );

	it( 'surfaces validation reasons and stays on draft when publish is rejected', async () => {
		mockGets( { importer: DRAFT } );
		// ImporterValidator::validateForPublish returns a field-keyed map, which
		// serializes to a JSON object — not the array the plan's fixtures once assumed.
		restClient.post.mockRejectedValue( {
			code: 'validation_failed',
			message: 'Importer is not valid',
			status: 422,
			data: { status: 422, errors: { field_mapping: 'required' } },
		} );
		const { result } = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( result.current.phase ).toBe( RUN_PHASES.DRAFT )
		);

		await act( async () => {
			await result.current.publish();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.DRAFT );
		expect( result.current.validationErrors ).toEqual( [
			'field_mapping: required',
		] );
		expect( result.current.isPublishing ).toBe( false );
	} );

	it( 'stops the load sequence when unmounted mid-flight', async () => {
		let resolveImporter;
		restClient.get.mockImplementation(
			() =>
				new Promise( ( resolve ) => {
					resolveImporter = resolve;
				} )
		);

		const { unmount } = renderHook( () => useImportRun( 'imp-1' ) );
		// Only the importer fetch is in flight at this point.
		expect( restClient.get ).toHaveBeenCalledTimes( 1 );

		unmount();
		await act( async () => {
			resolveImporter( PUBLISHED );
		} );

		// The unmount guard must short-circuit before the active-run lookup.
		expect( restClient.get ).toHaveBeenCalledTimes( 1 );
		expect( restClient.get ).not.toHaveBeenCalledWith(
			'import/active/imp-1'
		);
	} );
} );

describe( 'useImportRun — driver loop and controls', () => {
	beforeEach( () => {
		restClient.get.mockReset();
		restClient.post.mockReset();
	} );

	/**
	 * Queue POST responses by path: prepare once, then process in order.
	 *
	 * @param {Object} options         Options.
	 * @param {Object} options.prepare Prepare payload.
	 * @param {Array}  options.process Sequential process payloads.
	 */
	function mockRun( { prepare, process } ) {
		const queue = [ ...process ];
		restClient.post.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/prepare/' ) ) {
				return Promise.resolve( prepare );
			}
			if ( 'import/process' === path ) {
				return Promise.resolve( queue.shift() );
			}
			return Promise.resolve( { status: 'ok' } );
		} );
	}

	async function readyToRun() {
		mockGets( { importer: PUBLISHED } );
		const rendered = renderHook( () => useImportRun( 'imp-1' ) );
		await waitFor( () =>
			expect( rendered.result.current.phase ).toBe( RUN_PHASES.IDLE )
		);
		return rendered;
	}

	it( 'drives a two-chunk run to completion', async () => {
		mockRun( {
			prepare: {
				log_id: 5,
				total_records: 4,
				total_chunks: 2,
				reconciliation: { removed: 0, restored: 0 },
			},
			process: [
				{
					status: 'running',
					next_chunk_index: 1,
					resume_offset: 0,
					stats: { processed: 2, created: 2 },
				},
				{
					status: 'completed',
					stats: { processed: 4, created: 4 },
				},
			],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.COMPLETED );
		expect( result.current.stats.processed ).toBe( 4 );
		expect( result.current.totalRecords ).toBe( 4 );
		expect( restClient.post ).toHaveBeenCalledWith( 'import/process', {
			importer_id: 'imp-1',
			chunk_index: 0,
			resume_offset: 0,
		} );
	} );

	it( 'auto-continues a budget pause without a click and reports throttling', async () => {
		mockRun( {
			prepare: { log_id: 5, total_records: 4, total_chunks: 1 },
			process: [
				{
					status: 'paused',
					reason: 'time',
					chunk_index: 0,
					resume_offset: 2,
					stats: { processed: 2 },
				},
				{ status: 'completed', stats: { processed: 4 } },
			],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.COMPLETED );
		// three POSTs: prepare, the throttled chunk, then the continuation
		expect( restClient.post ).toHaveBeenCalledTimes( 3 );
		expect( result.current.throttle ).toBeNull();
	} );

	it( 'reports truncated when a completed run fell short', async () => {
		mockRun( {
			prepare: { log_id: 5, total_records: 10, total_chunks: 1 },
			process: [ { status: 'completed', stats: { processed: 3 } } ],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.TRUNCATED );
	} );

	it( 'aborts when the cursor stops advancing', async () => {
		mockRun( {
			prepare: { log_id: 5, total_records: 99, total_chunks: 1 },
			process: [
				{
					status: 'paused',
					reason: 'time',
					chunk_index: 0,
					resume_offset: 7,
					stats: { processed: 7 },
				},
				{
					status: 'paused',
					reason: 'time',
					chunk_index: 0,
					resume_offset: 7,
					stats: { processed: 7 },
				},
			],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.ERROR );
		expect( result.current.error.code ).toBe( 'no_progress' );
	} );

	it( 'halts on pause and can resume from the stored cursor', async () => {
		const { result } = await readyToRun();
		let processCalls = 0;
		restClient.post.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/prepare/' ) ) {
				return Promise.resolve( {
					log_id: 5,
					total_records: 4,
					total_chunks: 2,
				} );
			}
			if ( 'import/process' === path ) {
				processCalls += 1;
				if ( 1 === processCalls ) {
					// The user clicks Pause while chunk 0 is still in flight. pause() mutates
					// its ref synchronously, so the loop observes it on this very response —
					// deterministic without any timing games. Pausing BEFORE start() would
					// not work: start() clears a stale request by design.
					result.current.pause();
					return Promise.resolve( {
						status: 'running',
						next_chunk_index: 1,
						resume_offset: 0,
						stats: { processed: 2 },
					} );
				}
				return Promise.resolve( {
					status: 'completed',
					stats: { processed: 4 },
				} );
			}
			return Promise.resolve( { status: 'ok' } );
		} );

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.PAUSED );
		expect( result.current.canResume ).toBe( true );
		expect( restClient.post ).toHaveBeenCalledWith( 'import/pause/imp-1' );

		await act( async () => {
			await result.current.resume();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.COMPLETED );
		expect( restClient.post ).toHaveBeenCalledWith( 'import/resume/imp-1' );
	} );

	it( 'does not carry a stale pause request into the next run', async () => {
		const { result } = await readyToRun();
		restClient.post.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/prepare/' ) ) {
				return Promise.resolve( {
					log_id: 6,
					total_records: 2,
					total_chunks: 1,
				} );
			}
			if ( 'import/process' === path ) {
				return Promise.resolve( {
					status: 'completed',
					stats: { processed: 2 },
				} );
			}
			return Promise.resolve( { status: 'ok' } );
		} );

		// Pause, then cancel, then start fresh — the earlier request must not halt this run.
		await act( async () => {
			await result.current.pause();
		} );
		await act( async () => {
			await result.current.cancel();
		} );
		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.COMPLETED );
	} );

	it( 'reaches cancelled with its counters intact', async () => {
		mockRun( {
			prepare: { log_id: 5, total_records: 4, total_chunks: 1 },
			process: [ { status: 'completed', stats: { processed: 4 } } ],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.cancel();
		} );

		// abortedRef must not be the unmount guard, or this state change never lands.
		expect( result.current.phase ).toBe( RUN_PHASES.CANCELLED );
		expect( restClient.post ).toHaveBeenCalledWith( 'import/cancel/imp-1' );
	} );

	it( 'does not fabricate a cancellation when a failed prepare left nothing to cancel', async () => {
		const { result } = await readyToRun();
		restClient.post.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/prepare/' ) ) {
				// e.g. an unreachable remote API — no log row is ever created for this run.
				return Promise.reject( {
					code: 'source_fetch_failed',
					message: 'Could not reach the remote source',
					status: 502,
					data: null,
				} );
			}
			if ( path.startsWith( 'import/cancel/' ) ) {
				return Promise.reject( {
					code: 'not_runnable',
					message: 'No active run for this importer',
					status: 409,
					data: null,
				} );
			}
			return Promise.resolve( { status: 'ok' } );
		} );

		await act( async () => {
			await result.current.start();
		} );
		expect( result.current.phase ).toBe( RUN_PHASES.ERROR );

		await act( async () => {
			await result.current.cancel();
		} );

		// A 409 not_runnable means there was nothing to cancel — the phase (and its real
		// error message) must be left alone rather than replaced by a fabricated summary.
		expect( result.current.phase ).toBe( RUN_PHASES.ERROR );
		expect( result.current.error.code ).toBe( 'source_fetch_failed' );
	} );

	it( 'lands on error, not a fabricated cancellation, when the cancel request itself fails', async () => {
		const { result } = await readyToRun();
		restClient.post.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/cancel/' ) ) {
				// A genuine failure while a run really was active — not the 'nothing to
				// cancel' 409 the previous test covers.
				return Promise.reject( {
					code: 'internal_error',
					message: 'Something went wrong on the server',
					status: 500,
					data: null,
				} );
			}
			return Promise.resolve( { status: 'ok' } );
		} );

		await act( async () => {
			await result.current.cancel();
		} );

		// Must not be mislabeled 'cancelled' (the pre-fix bug this guards against), and
		// must not strand the user on a dead 'running' phase with no actions either — it
		// moves to 'error', which (with Fix 2a) offers Run and, if a cursor survives, Resume.
		expect( result.current.phase ).toBe( RUN_PHASES.ERROR );
		expect( result.current.error.code ).toBe( 'internal_error' );
	} );

	it( 'clears stale stats when a new run attempt begins, even on a failure path', async () => {
		mockRun( {
			prepare: { log_id: 5, total_records: 4, total_chunks: 1 },
			process: [
				{
					status: 'completed',
					stats: { processed: 4, errors: [ 'title_required' ] },
				},
			],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );
		expect( result.current.phase ).toBe( RUN_PHASES.COMPLETED );
		expect( result.current.stats.errors ).toEqual( [ 'title_required' ] );

		restClient.post.mockRejectedValue( {
			code: 'not_publishable',
			message: 'Importer must be published before running',
			status: 400,
			data: null,
		} );

		await act( async () => {
			await result.current.start();
		} );

		// The publish gate must not render the previous run's issues.
		expect( result.current.phase ).toBe( RUN_PHASES.DRAFT );
		expect( result.current.stats ).toBeNull();
	} );

	it( 'resets totalRecords/totalChunks when a new run attempt begins, even on a failure path', async () => {
		mockRun( {
			prepare: { log_id: 5, total_records: 4, total_chunks: 2 },
			process: [ { status: 'completed', stats: { processed: 4 } } ],
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );
		expect( result.current.phase ).toBe( RUN_PHASES.COMPLETED );
		expect( result.current.totalRecords ).toBe( 4 );
		expect( result.current.totalChunks ).toBe( 2 );

		restClient.post.mockRejectedValue( {
			code: 'source_fetch_failed',
			message: 'Could not reach the remote source',
			status: 502,
			data: null,
		} );

		await act( async () => {
			await result.current.start();
		} );

		// Otherwise RunImportPage's totalRecords > 0 progress-panel gate (Fix 4) passes on
		// stale data, rendering a "0 of {old total}" bar under the new error's alert.
		expect( result.current.phase ).toBe( RUN_PHASES.ERROR );
		expect( result.current.totalRecords ).toBe( 0 );
		expect( result.current.totalChunks ).toBe( 0 );
	} );

	it( 'routes a 409 on prepare into recovery', async () => {
		// Mount with no active run at all: the hook lands on IDLE, so RECOVERED
		// can only be reached below by the catch branch actually re-reading
		// import/active — not by whatever GET the mount itself already made.
		const { result } = await readyToRun();

		const ACTIVE = {
			log_id: 9,
			status: 'paused',
			total_records: 50,
			total_chunks: 1,
			chunk_index: 0,
			resume_offset: 20,
			stats: { processed: 20 },
		};
		restClient.get.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/active/' ) ) {
				return Promise.resolve( ACTIVE );
			}
			return Promise.resolve( PUBLISHED );
		} );
		const getCallsBefore = restClient.get.mock.calls.length;

		restClient.post.mockRejectedValue( {
			code: 'run_in_progress',
			message: 'A run is already pending, running, or paused',
			status: 409,
			data: null,
		} );

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.RECOVERED );
		expect( result.current.canResume ).toBe( true );
		// Only reachable by re-reading import/active — at mount it was 0.
		expect( result.current.totalRecords ).toBe( 50 );
		expect( restClient.get.mock.calls.length ).toBeGreaterThan(
			getCallsBefore
		);
		expect( restClient.get ).toHaveBeenLastCalledWith(
			'import/active/imp-1'
		);
	} );

	it( 'falls back to draft when prepare reports the importer is not publishable', async () => {
		const { result } = await readyToRun();
		restClient.post.mockRejectedValue( {
			code: 'not_publishable',
			message: 'Importer must be published before running',
			status: 400,
			data: null,
		} );

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.DRAFT );
	} );

	it( 'surfaces prepare validation reasons', async () => {
		const { result } = await readyToRun();
		// PrepareImportEndpoint forwards the same field-keyed map as publish() does.
		restClient.post.mockRejectedValue( {
			code: 'invalid_importer',
			message: 'Importer is not valid',
			status: 422,
			data: { status: 422, errors: { field_mapping: 'required' } },
		} );

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.ERROR );
		expect( result.current.validationErrors ).toEqual( [
			'field_mapping: required',
		] );
	} );

	it( 'stops offering resume when the server reports the run failed', async () => {
		// The server marks the log row `failed` before answering with this code, and
		// `failed` is terminal — it is not an active run, so import/resume answers 409
		// "No active run for this importer". Offering Resume here hands the user a
		// button that cannot work; they need Run.
		let call = 0;
		restClient.post.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/prepare/' ) ) {
				return Promise.resolve( {
					log_id: 5,
					total_records: 10,
					total_chunks: 3,
				} );
			}
			if ( 'import/process' === path ) {
				call += 1;
				if ( 1 === call ) {
					return Promise.resolve( {
						status: 'running',
						next_chunk_index: 1,
						resume_offset: 0,
						stats: { processed: 4 },
					} );
				}
				return Promise.reject( {
					code: 'import_failed',
					message:
						'The import run stopped on an error and has been marked failed.',
					status: 500,
					data: { status: 500 },
				} );
			}
			return Promise.resolve( { status: 'ok' } );
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.ERROR );
		expect( result.current.canResume ).toBe( false );
		// What the run already did is still on screen; only the offer to resume goes.
		expect( result.current.stats.processed ).toBe( 4 );

		// canResume alone would not prove the cursor was dropped, so drive a resume and
		// confirm it restarts from 0,0 rather than the chunk the failure stopped on.
		restClient.post.mockImplementation( ( path ) => {
			if ( 'import/process' === path ) {
				return Promise.resolve( {
					status: 'completed',
					stats: { processed: 10 },
				} );
			}
			return Promise.resolve( { status: 'ok' } );
		} );

		await act( async () => {
			await result.current.resume();
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'import/process', {
			importer_id: 'imp-1',
			chunk_index: 0,
			resume_offset: 0,
		} );
	} );

	it( 'keeps counters and offers resume when a process call throws', async () => {
		let call = 0;
		restClient.post.mockImplementation( ( path ) => {
			if ( path.startsWith( 'import/prepare/' ) ) {
				return Promise.resolve( {
					log_id: 5,
					total_records: 10,
					total_chunks: 3,
				} );
			}
			if ( 'import/process' === path ) {
				call += 1;
				if ( 1 === call ) {
					return Promise.resolve( {
						status: 'running',
						next_chunk_index: 1,
						resume_offset: 0,
						stats: { processed: 4 },
					} );
				}
				return Promise.reject( {
					code: 'network_error',
					message: 'offline',
					status: 0,
					data: null,
				} );
			}
			return Promise.resolve( { status: 'ok' } );
		} );
		const { result } = await readyToRun();

		await act( async () => {
			await result.current.start();
		} );

		expect( result.current.phase ).toBe( RUN_PHASES.ERROR );
		expect( result.current.stats.processed ).toBe( 4 );
		expect( result.current.canResume ).toBe( true );

		// canResume alone doesn't prove the *advanced* cursor (chunk 1) survived
		// rather than a reset to 0,0 — start() sets canResume true before the
		// loop even runs. Resume and confirm the next call uses chunk 1.
		restClient.post.mockImplementation( ( path ) => {
			if ( 'import/process' === path ) {
				return Promise.resolve( {
					status: 'completed',
					stats: { processed: 10 },
				} );
			}
			return Promise.resolve( { status: 'ok' } );
		} );

		await act( async () => {
			await result.current.resume();
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'import/process', {
			importer_id: 'imp-1',
			chunk_index: 1,
			resume_offset: 0,
		} );
	} );
} );

describe( 'toValidationList', () => {
	it( 'joins a field-keyed map into "field: reason" strings', () => {
		expect(
			toValidationList( {
				field_mapping: 'required',
				unique_field: 'required',
			} )
		).toEqual( [ 'field_mapping: required', 'unique_field: required' ] );
	} );

	it( 'passes an array through unchanged', () => {
		expect( toValidationList( [ 'mapping_required' ] ) ).toEqual( [
			'mapping_required',
		] );
	} );

	it( 'returns an empty list for null, undefined, a string, or an empty object', () => {
		expect( toValidationList( null ) ).toEqual( [] );
		expect( toValidationList( undefined ) ).toEqual( [] );
		expect( toValidationList( 'oops' ) ).toEqual( [] );
		expect( toValidationList( {} ) ).toEqual( [] );
	} );
} );
