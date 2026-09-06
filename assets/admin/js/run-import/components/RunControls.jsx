import { __ } from '@wordpress/i18n';
import { RUN_PHASES } from '../hooks/useImportRun.js';

const TERMINAL_PHASES = [
	RUN_PHASES.COMPLETED,
	RUN_PHASES.TRUNCATED,
	RUN_PHASES.CANCELLED,
];

/**
 * Run / Resume / Pause / Cancel, enabled per phase.
 *
 * @param {Object}   props                 Props.
 * @param {string}   props.phase           Current run phase.
 * @param {boolean}  props.canResume       Whether a cursor survives to resume from.
 * @param {Function} props.onStart         Start a fresh run.
 * @param {Function} props.onPause         Request a pause.
 * @param {Function} props.onResume        Resume from the stored cursor.
 * @param {Function} props.onCancelRequest Open the cancel confirmation.
 */
export function RunControls( {
	phase,
	canResume,
	onStart,
	onPause,
	onResume,
	onCancelRequest,
} ) {
	const isTerminal = TERMINAL_PHASES.includes( phase );
	// Error also offers Run — a failed prepare (source unreachable, file cleaned up,
	// unknown_type, …) creates no log row, so Cancel alone would strand the user with no
	// way back in. Resume stays available alongside it when a cursor survives.
	const showRun =
		RUN_PHASES.IDLE === phase || isTerminal || RUN_PHASES.ERROR === phase;
	const showPause = RUN_PHASES.RUNNING === phase;
	const showCancel =
		RUN_PHASES.RUNNING === phase ||
		RUN_PHASES.PAUSED === phase ||
		RUN_PHASES.RECOVERED === phase ||
		RUN_PHASES.ERROR === phase;

	let showResume = false;
	if ( RUN_PHASES.PAUSED === phase || RUN_PHASES.RECOVERED === phase ) {
		showResume = true;
	} else if ( RUN_PHASES.ERROR === phase && canResume ) {
		showResume = true;
	}

	return (
		<div className="mt-6 flex items-center gap-2">
			{ showRun && (
				<button
					type="button"
					onClick={ onStart }
					className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700"
				>
					{ __( 'Run import', 'flux-importer' ) }
				</button>
			) }
			{ showResume && (
				<button
					type="button"
					onClick={ onResume }
					className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700"
				>
					{ __( 'Resume', 'flux-importer' ) }
				</button>
			) }
			{ showPause && (
				<button
					type="button"
					onClick={ onPause }
					className="rounded border border-gray-300 px-4 py-2"
				>
					{ __( 'Pause', 'flux-importer' ) }
				</button>
			) }
			{ showCancel && (
				<button
					type="button"
					onClick={ onCancelRequest }
					className="rounded bg-red-600 px-4 py-2 text-white"
				>
					{ __( 'Cancel', 'flux-importer' ) }
				</button>
			) }
		</div>
	);
}
