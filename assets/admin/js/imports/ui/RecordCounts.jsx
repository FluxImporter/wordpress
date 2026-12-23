import { __, _n, _nx, sprintf } from '@wordpress/i18n';
import { formatNumber } from './format.js';

/**
 * Each count's words, the same on Jobs, the run log and the Run step ("2 created · 10 updated").
 * Keys follow the job's counters (EmDash `JobCounts`).
 */
const COUNTS = {
	/* translators: %s: a number of records. */
	created: ( n ) => _n( '%s created', '%s created', n, 'flux-importer' ),
	/* translators: %s: a number of records. */
	updated: ( n ) => _n( '%s updated', '%s updated', n, 'flux-importer' ),
	/* translators: %s: a number of entries a rollback restored. */
	reverted: ( n ) => _n( '%s restored', '%s restored', n, 'flux-importer' ),
	/* translators: %s: a number of entries a rollback deleted. */
	deleted: ( n ) => _n( '%s deleted', '%s deleted', n, 'flux-importer' ),
	recovered: ( n ) =>
		/* translators: %s: a number of entries a rollback brought back from the Trash. */
		_n( '%s brought back', '%s brought back', n, 'flux-importer' ),
	/* translators: %s: a number of entries a rollback kept. */
	kept: ( n ) => _n( '%s kept', '%s kept', n, 'flux-importer' ),
	unchanged: ( n ) =>
		/* translators: %s: a number of records. */
		_n( '%s unchanged', '%s unchanged', n, 'flux-importer' ),
	filtered: ( n ) =>
		/* translators: %s: a number of records. */
		_n( '%s filtered out', '%s filtered out', n, 'flux-importer' ),
	/* translators: %s: a number of records. */
	conflict: ( n ) => _n( '%s conflict', '%s conflicts', n, 'flux-importer' ),
	/* translators: %s: a number of records. */
	locked: ( n ) => _n( '%s locked', '%s locked', n, 'flux-importer' ),
	removed: ( n ) =>
		/* translators: %s: a number of entries an import moved to the Trash or unpublished, missing from its feed. */
		_n( '%s removed', '%s removed', n, 'flux-importer' ),
	failed: ( n ) =>
		/* translators: %s: a number of records. */
		_nx( '%s failed', '%s failed', n, 'records', 'flux-importer' ),
	childrenCreated: ( n ) =>
		/* translators: %s: a number of child records (template-format.md §13). */
		_n( '%s child created', '%s children created', n, 'flux-importer' ),
	childrenUpdated: ( n ) =>
		/* translators: %s: a number of child records. */
		_n( '%s child updated', '%s children updated', n, 'flux-importer' ),
	childrenRemoved: ( n ) =>
		/* translators: %s: a number of child records an import unpublished or moved to the Trash. */
		_n( '%s child removed', '%s children removed', n, 'flux-importer' ),
};

/** The order counts are read in, wherever they appear. */
const ORDER = [
	'created',
	'updated',
	'reverted',
	'deleted',
	'recovered',
	'kept',
	'removed',
	'childrenCreated',
	'childrenUpdated',
	'childrenRemoved',
	'unchanged',
	'filtered',
	'conflict',
	'locked',
	'failed',
];

/** Keys whose count, when not zero, is a problem: shown in the error colour. */
const PROBLEMS = new Set( [ 'failed', 'conflict' ] );

/**
 * Record counts as one line: zero counts hidden, numbers bold, problems in the error
 * colour, "No changes" when every count is zero. `quiet` keys (unchanged, say) are left
 * out unless they are the only counts that are not zero.
 *
 * @param {Object}   props
 * @param {Object}   props.counts Counts by key; missing keys are zero.
 * @param {string[]} props.quiet  Keys shown only when nothing else is.
 * @return {JSX.Element} The line.
 */
export function RecordCounts( { counts, quiet = [] } ) {
	const nonZero = ORDER.filter( ( key ) => ( counts[ key ] ?? 0 ) > 0 );
	const loud = nonZero.filter( ( key ) => ! quiet.includes( key ) );
	const shown = loud.length > 0 ? loud : nonZero;

	if ( 0 === shown.length ) {
		return (
			<p className="flux-imports-counts">
				{ __( 'No changes', 'flux-importer' ) }
			</p>
		);
	}

	return (
		<p className="flux-imports-counts">
			{ shown.map( ( key, i ) => {
				const n = counts[ key ];
				const number = formatNumber( n );
				const [ before, after ] = sprintf(
					COUNTS[ key ]( n ),
					'\u0000'
				).split( '\u0000' );
				return (
					<span key={ key }>
						{ i > 0 ? ' · ' : null }
						<span
							className={
								PROBLEMS.has( key ) ? 'is-error' : undefined
							}
						>
							{ before }
							<strong>{ number }</strong>
							{ after }
						</span>
					</span>
				);
			} ) }
		</p>
	);
}
