import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { CompletionSummary } from './components/CompletionSummary.jsx';
import { ConfirmDialog } from './components/ConfirmDialog.jsx';
import { ImporterPicker } from './components/ImporterPicker.jsx';
import { IssueList } from './components/IssueList.jsx';
import { ProgressPanel } from './components/ProgressPanel.jsx';
import { PublishGate } from './components/PublishGate.jsx';
import { RunControls } from './components/RunControls.jsx';
import { RunHeader } from './components/RunHeader.jsx';
import { RUN_PHASES, useImportRun } from './hooks/useImportRun.js';

const TERMINAL_PHASES = [
	RUN_PHASES.COMPLETED,
	RUN_PHASES.TRUNCATED,
	RUN_PHASES.CANCELLED,
];

const PROGRESS_PHASES = [
	RUN_PHASES.PREPARING,
	RUN_PHASES.RUNNING,
	RUN_PHASES.PAUSED,
	RUN_PHASES.RECOVERED,
	RUN_PHASES.ERROR,
];

/**
 * Read the importer id from the admin URL — the same param the importer list links with.
 *
 * @return {string} Importer id, or an empty string.
 */
function readImporterId() {
	return (
		new URLSearchParams( window.location.search ).get( 'importer_id' ) || ''
	);
}

export function RunImportPage() {
	const [ importerId ] = useState( readImporterId );
	const run = useImportRun( importerId );
	const [ isConfirmingCancel, setIsConfirmingCancel ] = useState( false );

	const showProgress =
		PROGRESS_PHASES.includes( run.phase ) &&
		! TERMINAL_PHASES.includes( run.phase ) &&
		run.totalRecords > 0;
	const showControls =
		RUN_PHASES.LOADING !== run.phase &&
		RUN_PHASES.NO_IMPORTER !== run.phase &&
		RUN_PHASES.NOT_FOUND !== run.phase &&
		RUN_PHASES.DRAFT !== run.phase;

	function handleConfirmCancel() {
		setIsConfirmingCancel( false );
		run.cancel();
	}

	return (
		<div className="p-6">
			<h1 className="text-2xl font-semibold">
				{ __( 'Run Import', 'flux-importer' ) }
			</h1>

			<div className="mt-6">
				{ RUN_PHASES.LOADING === run.phase && (
					<p>{ __( 'Loading importer…', 'flux-importer' ) }</p>
				) }

				{ RUN_PHASES.NO_IMPORTER === run.phase && <ImporterPicker /> }

				{ RUN_PHASES.NOT_FOUND === run.phase && (
					<div className="rounded-lg border border-gray-200 bg-gray-50 p-12 text-center">
						<p className="text-gray-600">
							{ __(
								'That importer no longer exists.',
								'flux-importer'
							) }
						</p>
						<a
							href="admin.php?page=flux-importer"
							className="mt-4 inline-block text-blue-600 hover:underline"
						>
							{ __( 'Back to all importers', 'flux-importer' ) }
						</a>
					</div>
				) }

				{ run.importer && <RunHeader importer={ run.importer } /> }

				{ RUN_PHASES.DRAFT === run.phase && (
					<PublishGate
						onPublish={ run.publish }
						isPublishing={ run.isPublishing }
						validationErrors={ run.validationErrors }
						error={ run.error }
					/>
				) }

				{ RUN_PHASES.IDLE === run.phase && (
					<p className="text-gray-600">
						{ sprintf(
							/* translators: %s: importer name. */
							__( 'Ready to run “%s”.', 'flux-importer' ),
							run.importer?.name || ''
						) }
					</p>
				) }

				{ RUN_PHASES.PREPARING === run.phase && (
					<p className="text-gray-600">
						{ __(
							'Preparing the import — fetching and chunking records…',
							'flux-importer'
						) }
					</p>
				) }

				{ RUN_PHASES.RECOVERED === run.phase && (
					<div
						role="alert"
						className="rounded border border-blue-200 bg-blue-50 p-4 text-blue-700"
					>
						<p>
							{ __(
								'A run for this importer is already in progress. Resume it to continue where it stopped, or cancel it to start over.',
								'flux-importer'
							) }
						</p>
					</div>
				) }

				{ RUN_PHASES.ERROR === run.phase && run.error && (
					<div
						role="alert"
						className="rounded border border-red-200 bg-red-50 p-4 text-red-700"
					>
						<p>
							{ sprintf(
								/* translators: %s: error message from the server. */
								__(
									'The run could not continue: %s',
									'flux-importer'
								),
								run.error.message
							) }
						</p>
					</div>
				) }

				{ RUN_PHASES.ERROR === run.phase && (
					<IssueList
						title={ __(
							'Fix these before running',
							'flux-importer'
						) }
						items={ run.validationErrors }
						tone="error"
					/>
				) }

				{ showProgress && (
					<ProgressPanel
						stats={ run.stats }
						totalRecords={ run.totalRecords }
						totalChunks={ run.totalChunks }
						throttle={ run.throttle }
					/>
				) }

				{ TERMINAL_PHASES.includes( run.phase ) && (
					<CompletionSummary
						phase={ run.phase }
						stats={ run.stats }
						totalRecords={ run.totalRecords }
						reconciliation={ run.reconciliation }
					/>
				) }

				{ /* Failures are shown as they accumulate, not only once the run ends. */ }
				<IssueList
					title={ __( 'Errors', 'flux-importer' ) }
					items={ run.stats?.errors }
					tone="error"
				/>
				<IssueList
					title={ __( 'Warnings', 'flux-importer' ) }
					items={ run.stats?.warnings }
					tone="warning"
				/>

				{ showControls && (
					<RunControls
						phase={ run.phase }
						canResume={ run.canResume }
						onStart={ run.start }
						onPause={ run.pause }
						onResume={ run.resume }
						onCancelRequest={ () => setIsConfirmingCancel( true ) }
					/>
				) }
			</div>

			{ isConfirmingCancel && (
				<ConfirmDialog
					title={ __( 'Cancel this run?', 'flux-importer' ) }
					body={ __(
						'Records already imported are kept, but the remaining queue is discarded — running again starts from the first record.',
						'flux-importer'
					) }
					confirmLabel={ __( 'Cancel run', 'flux-importer' ) }
					onConfirm={ handleConfirmCancel }
					onCancel={ () => setIsConfirmingCancel( false ) }
				/>
			) }
		</div>
	);
}
