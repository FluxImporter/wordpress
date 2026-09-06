import { __, sprintf } from '@wordpress/i18n';

/**
 * Live progress for an in-flight run.
 *
 * @param {Object} props              Props.
 * @param {Object} props.stats        Latest stats payload, or null.
 * @param {number} props.totalRecords Records the run expects to process.
 * @param {number} props.totalChunks  Chunks the run was split into.
 * @param {Object} props.throttle     {reason, atRecord} while auto-continuing, else null.
 */
export function ProgressPanel( {
	stats,
	totalRecords,
	totalChunks,
	throttle,
} ) {
	const processed = Number( stats?.processed ?? 0 );
	const total = Number( totalRecords ?? 0 );
	const percent =
		total > 0
			? Math.min( 100, Math.round( ( processed / total ) * 100 ) )
			: 0;

	return (
		<div className="rounded-lg border border-gray-200 bg-white p-6">
			<div
				role="progressbar"
				aria-label={ __( 'Import progress', 'flux-importer' ) }
				aria-valuenow={ processed }
				aria-valuemin={ 0 }
				aria-valuemax={ total }
				className="h-3 w-full overflow-hidden rounded bg-gray-100"
			>
				<div
					className="h-3 bg-blue-600"
					style={ { width: `${ percent }%` } }
				/>
			</div>

			<div role="status" className="mt-4 flex flex-wrap gap-6 text-sm">
				<Counter
					label={ __( 'Processed', 'flux-importer' ) }
					value={ sprintf(
						/* translators: 1: records processed, 2: total records. */
						__( '%1$d of %2$d', 'flux-importer' ),
						processed,
						total
					) }
				/>
				<Counter
					label={ __( 'Created', 'flux-importer' ) }
					value={ Number( stats?.created ?? 0 ) }
				/>
				<Counter
					label={ __( 'Updated', 'flux-importer' ) }
					value={ Number( stats?.updated ?? 0 ) }
				/>
				<Counter
					label={ __( 'Failed', 'flux-importer' ) }
					value={ Number( stats?.failed ?? 0 ) }
				/>
				{ totalChunks > 0 && (
					<Counter
						label={ __( 'Chunks', 'flux-importer' ) }
						value={ totalChunks }
					/>
				) }
			</div>

			{ throttle && (
				<p className="mt-4 text-sm text-gray-500">
					{ sprintf(
						/* translators: %d: record number the server paused at. */
						__(
							'Server throttled at record %d — continuing.',
							'flux-importer'
						),
						Number( throttle.atRecord ?? 0 )
					) }
				</p>
			) }
		</div>
	);
}

function Counter( { label, value } ) {
	return (
		<div>
			<div className="text-xs uppercase tracking-wide text-gray-500">
				{ label }
			</div>
			<div className="font-medium text-gray-900">{ value }</div>
		</div>
	);
}
