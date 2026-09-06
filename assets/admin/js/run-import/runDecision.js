/**
 * Pure decision logic for the import driver loop. No imports, no I/O.
 *
 * Two server behaviours are resolved here rather than at the call site. The server emits
 * `paused` both for a deliberate user pause and for its own 25s execution budget, and emits an
 * identical `completed` body whether the run genuinely finished or its queue chunk had merely
 * expired. Keeping those judgements in one pure function makes them exhaustively testable.
 */

export const RUN_ACTIONS = {
	CONTINUE: 'continue',
	HALT: 'halt',
	DONE: 'done',
	TRUNCATED: 'truncated',
	ABORT: 'abort',
};

/**
 * Decide what the driver loop should do after a process response.
 *
 * @param {Object}      response               The unwrapped POST import/process payload.
 * @param {Object}      context                Loop context.
 * @param {boolean}     context.pauseRequested Whether the user has asked to pause.
 * @param {number|null} context.lastChunkIndex Chunk index of the previous decision.
 * @param {number|null} context.lastOffset     Resume offset of the previous decision.
 * @param {number}      context.totalRecords   Records the run expects to process.
 * @return {Object} The decision to act on.
 */
export function decideNext( response, context ) {
	const { pauseRequested, lastChunkIndex, lastOffset, totalRecords } =
		context;
	const status = response?.status;

	if ( 'completed' === status ) {
		const processed = Number( response?.stats?.processed ?? 0 );
		const total = Number( totalRecords ?? 0 );
		// The server returns this same body when a queue chunk is merely missing, so a short
		// count is the only signal that the run ended early rather than finishing.
		if ( total > 0 && processed < total ) {
			return { action: RUN_ACTIONS.TRUNCATED, processed, total };
		}
		return { action: RUN_ACTIONS.DONE };
	}

	if ( 'running' === status ) {
		const chunkIndex = Number( response?.next_chunk_index ?? 0 );
		if ( pauseRequested ) {
			// Halt on a chunk boundary so Resume restarts cleanly.
			return { action: RUN_ACTIONS.HALT, chunkIndex, resumeOffset: 0 };
		}
		return {
			action: RUN_ACTIONS.CONTINUE,
			chunkIndex,
			resumeOffset: 0,
			throttled: false,
			reason: null,
		};
	}

	if ( 'paused' === status ) {
		const chunkIndex = Number( response?.chunk_index ?? 0 );
		const resumeOffset = Number( response?.resume_offset ?? 0 );
		if ( pauseRequested ) {
			return { action: RUN_ACTIONS.HALT, chunkIndex, resumeOffset };
		}
		// At least one record is processed before the budget check, so an unchanged cursor
		// means the run has stalled rather than throttled.
		if ( lastChunkIndex === chunkIndex && lastOffset === resumeOffset ) {
			return { action: RUN_ACTIONS.ABORT, reason: 'no_progress' };
		}
		return {
			action: RUN_ACTIONS.CONTINUE,
			chunkIndex,
			resumeOffset,
			throttled: true,
			reason: response?.reason ?? null,
		};
	}

	return { action: RUN_ACTIONS.ABORT, reason: 'unknown_status' };
}
