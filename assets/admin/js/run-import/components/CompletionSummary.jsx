import { __, sprintf } from '@wordpress/i18n';
import { RUN_PHASES } from '../hooks/useImportRun.js';

/**
 * Terminal-state summary. Covers completed, truncated and cancelled runs — a cancelled run still
 * imported real records, so hiding its counters would misrepresent the result.
 *
 * @param {Object} props                Props.
 * @param {string} props.phase          Terminal run phase.
 * @param {Object} props.stats          Final stats payload.
 * @param {number} props.totalRecords   Records the run expected to process.
 * @param {Object} props.reconciliation {removed, restored}, or null.
 */
export function CompletionSummary( {
	phase,
	stats,
	totalRecords,
	reconciliation,
} ) {
	const processed = Number( stats?.processed ?? 0 );
	const total = Number( totalRecords ?? 0 );

	return (
		<div className="mt-6 rounded-lg border border-gray-200 bg-white p-6">
			{ RUN_PHASES.TRUNCATED === phase && (
				<div
					role="alert"
					className="rounded border border-yellow-200 bg-yellow-50 p-4 text-yellow-700"
				>
					<p className="font-medium">
						{ sprintf(
							/* translators: 1: records processed, 2: total expected. */
							__(
								'The run ended early — %1$d of %2$d records were processed.',
								'flux-importer'
							),
							processed,
							total
						) }
					</p>
					<p className="mt-1 text-sm">
						{ __(
							'Its queued records may have expired, or another session cancelled it. Running again re-imports from the start.',
							'flux-importer'
						) }
					</p>
				</div>
			) }

			{ RUN_PHASES.COMPLETED === phase && (
				<p role="status" className="font-medium text-green-600">
					{ sprintf(
						/* translators: %d: number of records processed. */
						__(
							'Import complete — %d records processed.',
							'flux-importer'
						),
						processed
					) }
				</p>
			) }

			{ RUN_PHASES.CANCELLED === phase && (
				<p role="status" className="font-medium text-gray-700">
					{ __(
						'Import cancelled. Records already imported were kept.',
						'flux-importer'
					) }
				</p>
			) }

			<dl className="mt-4 flex flex-wrap gap-6 text-sm">
				<Stat
					label={ __( 'Created', 'flux-importer' ) }
					value={ Number( stats?.created ?? 0 ) }
				/>
				<Stat
					label={ __( 'Updated', 'flux-importer' ) }
					value={ Number( stats?.updated ?? 0 ) }
				/>
				<Stat
					label={ __( 'Failed', 'flux-importer' ) }
					value={ Number( stats?.failed ?? 0 ) }
				/>
				<Stat
					label={ __( 'Processed', 'flux-importer' ) }
					value={ processed }
				/>
				{ reconciliation && (
					<Stat
						label={ __( 'Removed', 'flux-importer' ) }
						value={ Number( reconciliation.removed ?? 0 ) }
					/>
				) }
				{ reconciliation && (
					<Stat
						label={ __( 'Restored', 'flux-importer' ) }
						value={ Number( reconciliation.restored ?? 0 ) }
					/>
				) }
			</dl>
		</div>
	);
}

function Stat( { label, value } ) {
	return (
		<div>
			<dt className="text-xs uppercase tracking-wide text-gray-500">
				{ label }
			</dt>
			<dd className="font-medium text-gray-900">{ value }</dd>
		</div>
	);
}
