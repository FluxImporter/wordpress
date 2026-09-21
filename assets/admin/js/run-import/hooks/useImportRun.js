import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { restClient } from '../../shared/restClient.js';
import { toValidationList } from '../../shared/toValidationList.js';
import { decideNext, RUN_ACTIONS } from '../runDecision.js';

// Re-exported so the existing importers of this module keep working now that the
// edit flow needs the same normaliser.
export { toValidationList };

export const RUN_PHASES = {
	LOADING: 'loading',
	NO_IMPORTER: 'no-importer',
	NOT_FOUND: 'not-found',
	DRAFT: 'draft',
	IDLE: 'idle',
	RECOVERED: 'recovered',
	PREPARING: 'preparing',
	RUNNING: 'running',
	PAUSED: 'paused',
	COMPLETED: 'completed',
	TRUNCATED: 'truncated',
	CANCELLED: 'cancelled',
	ERROR: 'error',
};

const ABORT_MESSAGES = {
	no_progress: __(
		'The run stopped making progress and was halted to avoid looping.',
		'flux-importer'
	),
	unknown_status: __(
		'The server returned an unrecognized run status.',
		'flux-importer'
	),
};

/**
 * Drives a chunked import run for one importer.
 *
 * @param {string} importerId Importer UUID, or an empty string when none is selected.
 * @return {Object} Run state and actions.
 */
export function useImportRun( importerId ) {
	const [ phase, setPhase ] = useState( RUN_PHASES.LOADING );
	const [ importer, setImporter ] = useState( null );
	const [ stats, setStats ] = useState( null );
	const [ totalRecords, setTotalRecords ] = useState( 0 );
	const [ totalChunks, setTotalChunks ] = useState( 0 );
	const [ reconciliation, setReconciliation ] = useState( null );
	const [ error, setError ] = useState( null );
	const [ validationErrors, setValidationErrors ] = useState( [] );
	const [ isPublishing, setIsPublishing ] = useState( false );
	const [ throttle, setThrottle ] = useState( null );
	const [ canResume, setCanResume ] = useState( false );

	// Blocks every setState once the component is gone. Distinct from the abort flag added in
	// Task 9 — a user cancelling is still watching the page and must still see state change.
	const unmountedRef = useRef( false );
	const cursorRef = useRef( null );
	// The loop reads the record total from a ref; state would be stale inside its closure.
	const totalRecordsRef = useRef( 0 );
	// Halts the loop at the next decision point. Not the unmount guard: setState must still run.
	const pauseRequestedRef = useRef( false );
	// Stops the loop immediately on cancel. Also NOT the unmount guard — a cancelling user is
	// still watching the page and must see phase 'cancelled' and its summary.
	const abortedRef = useRef( false );
	const loopRunningRef = useRef( false );

	useEffect( () => {
		return () => {
			unmountedRef.current = true;
		};
	}, [] );

	const storeCursor = useCallback( ( chunkIndex, resumeOffset ) => {
		cursorRef.current = { chunkIndex, resumeOffset };
		setCanResume( true );
	}, [] );

	const applyActiveRun = useCallback(
		( active ) => {
			const total = Number( active.total_records ?? 0 );
			totalRecordsRef.current = total;
			// Goes through storeCursor (not a direct ref assignment) so canResume is true —
			// otherwise a recovered run that fails its first chunk strands the user: phase
			// becomes 'error' with no cursor, and RunControls withholds Resume.
			storeCursor(
				Number( active.chunk_index ?? 0 ),
				Number( active.resume_offset ?? 0 )
			);
			setTotalRecords( total );
			setTotalChunks( Number( active.total_chunks ?? 0 ) );
			setStats( active.stats ?? null );
			setReconciliation( active.stats?.reconciliation ?? null );
			// Never auto-start: a recovered run always waits for an explicit Resume.
			setPhase( RUN_PHASES.RECOVERED );
		},
		[ storeCursor ]
	);

	const runLoop = useCallback( async () => {
		if ( loopRunningRef.current ) {
			return;
		}
		loopRunningRef.current = true;
		let lastChunkIndex = null;
		let lastOffset = null;
		try {
			for (;;) {
				if ( abortedRef.current || unmountedRef.current ) {
					return;
				}
				const cursor = cursorRef.current ?? {
					chunkIndex: 0,
					resumeOffset: 0,
				};
				let response;
				try {
					response = await restClient.post( 'import/process', {
						importer_id: importerId,
						chunk_index: cursor.chunkIndex,
						// Required even on the first call; the endpoint 400s without it.
						resume_offset: cursor.resumeOffset,
					} );
				} catch ( err ) {
					if ( abortedRef.current || unmountedRef.current ) {
						return;
					}
					// 'import_failed' is the endpoint's terminal answer: it has
					// already written the log row to `failed`, which is not an
					// active run, so import/resume answers 409 "No active run for
					// this importer" and Resume becomes a button that cannot work.
					// Drop the cursor so RunControls offers Run instead.
					//
					// Only this code. Every other rejection here — a network blip,
					// a gateway 5xx, an expired nonce — leaves the row active and
					// genuinely resumable, and for those the cursor is exactly what
					// lets the user carry on from where the run broke.
					if ( 'import_failed' === err?.code ) {
						cursorRef.current = null;
						setCanResume( false );
					}
					setError( err );
					setThrottle( null );
					setPhase( RUN_PHASES.ERROR );
					return;
				}
				if ( abortedRef.current || unmountedRef.current ) {
					return;
				}
				if ( response?.stats ) {
					setStats( response.stats );
				}

				const decision = decideNext( response, {
					pauseRequested: pauseRequestedRef.current,
					lastChunkIndex,
					lastOffset,
					totalRecords: totalRecordsRef.current,
				} );

				if ( RUN_ACTIONS.CONTINUE === decision.action ) {
					lastChunkIndex = decision.chunkIndex;
					lastOffset = decision.resumeOffset;
					storeCursor( decision.chunkIndex, decision.resumeOffset );
					setThrottle(
						decision.throttled
							? {
									reason: decision.reason,
									atRecord: decision.resumeOffset,
							  }
							: null
					);
					continue;
				}

				setThrottle( null );

				if ( RUN_ACTIONS.HALT === decision.action ) {
					storeCursor( decision.chunkIndex, decision.resumeOffset );
					setPhase( RUN_PHASES.PAUSED );
					return;
				}
				if ( RUN_ACTIONS.DONE === decision.action ) {
					cursorRef.current = null;
					setCanResume( false );
					setPhase( RUN_PHASES.COMPLETED );
					return;
				}
				if ( RUN_ACTIONS.TRUNCATED === decision.action ) {
					cursorRef.current = null;
					setCanResume( false );
					setPhase( RUN_PHASES.TRUNCATED );
					return;
				}
				setError( {
					code: decision.reason,
					message:
						ABORT_MESSAGES[ decision.reason ] ??
						__( 'The run could not continue.', 'flux-importer' ),
					status: 0,
					data: null,
				} );
				setPhase( RUN_PHASES.ERROR );
				return;
			}
		} finally {
			loopRunningRef.current = false;
		}
	}, [ importerId, storeCursor ] );

	const load = useCallback( async () => {
		try {
			const row = await restClient.get( `importers/${ importerId }` );
			if ( unmountedRef.current ) {
				return;
			}
			setImporter( row );
			const active = await restClient.get(
				`import/active/${ importerId }`
			);
			if ( unmountedRef.current ) {
				return;
			}
			if ( active ) {
				applyActiveRun( active );
				return;
			}
			setPhase(
				'published' === row?.status ? RUN_PHASES.IDLE : RUN_PHASES.DRAFT
			);
		} catch ( err ) {
			if ( unmountedRef.current ) {
				return;
			}
			if ( 404 === err?.status ) {
				setPhase( RUN_PHASES.NOT_FOUND );
				return;
			}
			setError( err );
			setPhase( RUN_PHASES.ERROR );
		}
	}, [ importerId, applyActiveRun ] );

	useEffect( () => {
		if ( ! importerId ) {
			setPhase( RUN_PHASES.NO_IMPORTER );
			return;
		}
		load();
	}, [ importerId, load ] );

	const publish = useCallback( async () => {
		setIsPublishing( true );
		setError( null );
		setValidationErrors( [] );
		try {
			await restClient.post( `importers/${ importerId }/publish` );
			if ( unmountedRef.current ) {
				return;
			}
			setImporter( ( prev ) =>
				prev ? { ...prev, status: 'published' } : prev
			);
			setPhase( RUN_PHASES.IDLE );
		} catch ( err ) {
			if ( unmountedRef.current ) {
				return;
			}
			setError( err );
			setValidationErrors( toValidationList( err?.data?.errors ) );
			// Stay on DRAFT so the gate keeps its validation list on screen.
		} finally {
			if ( ! unmountedRef.current ) {
				setIsPublishing( false );
			}
		}
	}, [ importerId ] );

	const start = useCallback( async () => {
		setError( null );
		setValidationErrors( [] );
		setThrottle( null );
		// Cleared here — not only on a successful prepare — so a new attempt never renders
		// the previous run's Errors/Warnings while it is still preparing, recovering, or
		// failing. applyActiveRun (run_in_progress -> recovered) repopulates it afterwards.
		setStats( null );
		// Same reasoning for the counters: otherwise a failed prepare on a *second* run
		// leaves the prior run's totalRecords in place, and the progress-panel gate in
		// RunImportPage (totalRecords > 0) passes on stale data, showing a "0 of {old
		// total}" bar under the error alert. Reset before the prepare call; both the
		// success path below and applyActiveRun (run_in_progress -> recovered) re-set them
		// from a live response before anything reads totalRecordsRef again.
		totalRecordsRef.current = 0;
		setTotalRecords( 0 );
		setTotalChunks( 0 );
		abortedRef.current = false;
		// A stale pause request from an earlier run must not halt this one after chunk 0.
		pauseRequestedRef.current = false;
		setPhase( RUN_PHASES.PREPARING );
		let prepared;
		try {
			prepared = await restClient.post(
				`import/prepare/${ importerId }`
			);
		} catch ( err ) {
			if ( unmountedRef.current ) {
				return;
			}
			if ( 'not_publishable' === err?.code ) {
				setPhase( RUN_PHASES.DRAFT );
				return;
			}
			if ( 'run_in_progress' === err?.code ) {
				// A second tab or a stale page. Re-read the run rather than dead-ending.
				try {
					const active = await restClient.get(
						`import/active/${ importerId }`
					);
					if ( unmountedRef.current ) {
						return;
					}
					if ( active ) {
						applyActiveRun( active );
						return;
					}
				} catch {
					// Fall through to the generic error below.
				}
				if ( unmountedRef.current ) {
					return;
				}
			}
			setError( err );
			setValidationErrors( toValidationList( err?.data?.errors ) );
			setPhase( RUN_PHASES.ERROR );
			return;
		}

		if ( unmountedRef.current ) {
			return;
		}
		const total = Number( prepared?.total_records ?? 0 );
		totalRecordsRef.current = total;
		setTotalRecords( total );
		setTotalChunks( Number( prepared?.total_chunks ?? 0 ) );
		setReconciliation( prepared?.reconciliation ?? null );
		storeCursor( 0, 0 );
		setPhase( RUN_PHASES.RUNNING );
		await runLoop();
	}, [ importerId, applyActiveRun, runLoop, storeCursor ] );

	const pause = useCallback( async () => {
		// Set first: the in-flight loop reads the ref, so a click lands immediately.
		pauseRequestedRef.current = true;
		try {
			await restClient.post( `import/pause/${ importerId }` );
		} catch {
			// Pause is advisory server-side; the loop halts regardless of this call.
		}
	}, [ importerId ] );

	const resume = useCallback( async () => {
		pauseRequestedRef.current = false;
		abortedRef.current = false;
		setError( null );
		try {
			await restClient.post( `import/resume/${ importerId }` );
		} catch {
			// Non-fatal: process flips the log back to running anyway.
		}
		if ( unmountedRef.current ) {
			return;
		}
		setPhase( RUN_PHASES.RUNNING );
		await runLoop();
	}, [ importerId, runLoop ] );

	const cancel = useCallback( async () => {
		// Set first, regardless of what the request below does: any in-flight loop must
		// stop immediately once the user asks to cancel.
		abortedRef.current = true;
		try {
			await restClient.post( `import/cancel/${ importerId }` );
		} catch ( err ) {
			if ( unmountedRef.current ) {
				return;
			}
			if ( 'not_runnable' === err?.code ) {
				// No run existed to cancel — e.g. a failed prepare that created no log
				// row. Not a real failure: leave the phase and its existing error alone
				// rather than fabricating a cancellation summary.
				return;
			}
			// A genuine failure (network error, 500, …) while a run really was active.
			// The local loop already stopped (abortedRef, above), but the server-side run
			// may still be resumable, so the cursor is kept and canResume is left as-is —
			// only the phase moves to error, so RunControls offers Run/Resume instead of
			// stranding the user on a dead 'running' phase with no actions available.
			setError( err );
			setPhase( RUN_PHASES.ERROR );
			return;
		}
		if ( unmountedRef.current ) {
			return;
		}
		cursorRef.current = null;
		setCanResume( false );
		setThrottle( null );
		setPhase( RUN_PHASES.CANCELLED );
	}, [ importerId ] );

	return {
		phase,
		importer,
		stats,
		totalRecords,
		totalChunks,
		reconciliation,
		throttle,
		error,
		validationErrors,
		canResume,
		isPublishing,
		publish,
		start,
		pause,
		resume,
		cancel,
	};
}
