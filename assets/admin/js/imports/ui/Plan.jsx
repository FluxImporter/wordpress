import { Button, SelectControl } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { listRecords } from '../home/jobs/api.js';
import {
	actionLabel,
	fieldLabel,
	refusal,
	shownValue,
} from '../home/jobs/words.js';
import { formatNumber } from './format.js';

/**
 * A dry run's plan, record by record (EmDash's Preview): the count strip, the Show filter, the
 * records table and Load more. The Jobs tab's plan dialog and the wizard's Preview step both show
 * it.
 */

/** Rows read at a time; Load more reads the next ones. */
const PAGE = 50;

// The count strip (EmDash's Preview): each counter with its words beside the number.
const TILES = [
	[ 'created', ( n ) => _n( 'to create', 'to create', n, 'flux-importer' ) ],
	[ 'updated', ( n ) => _n( 'to update', 'to update', n, 'flux-importer' ) ],
	[
		'unchanged',
		( n ) => _n( 'unchanged', 'unchanged', n, 'flux-importer' ),
	],
	[ 'removed', ( n ) => _n( 'to remove', 'to remove', n, 'flux-importer' ) ],
	// Child records (`template-format.md` §13), counted apart from their parents.
	[
		'childrenCreated',
		( n ) =>
			_n( 'child to create', 'children to create', n, 'flux-importer' ),
	],
	[
		'childrenUpdated',
		( n ) =>
			_n( 'child to update', 'children to update', n, 'flux-importer' ),
	],
	[
		'childrenRemoved',
		( n ) =>
			_n( 'child to remove', 'children to remove', n, 'flux-importer' ),
	],
	[ 'conflict', ( n ) => _n( 'conflict', 'conflicts', n, 'flux-importer' ) ],
	// Open in the editor (Task 24d): the run leaves it alone, as EmDash's Preview counts it.
	[ 'locked', ( n ) => _n( 'locked', 'locked', n, 'flux-importer' ) ],
	[ 'failed', ( n ) => _n( 'failed', 'failed', n, 'flux-importer' ) ],
	[
		'filtered',
		( n ) => _n( 'filtered out', 'filtered out', n, 'flux-importer' ),
	],
];

const SHOW = () => [
	{ value: 'all', label: __( 'All', 'flux-importer' ) },
	{ value: 'change', label: __( 'Will change', 'flux-importer' ) },
	{ value: 'failed', label: __( 'Failed', 'flux-importer' ) },
	{ value: 'conflict', label: __( 'Conflicts', 'flux-importer' ) },
	{ value: 'locked', label: __( 'Locked', 'flux-importer' ) },
	{ value: 'filtered', label: __( 'Filtered out', 'flux-importer' ) },
];

/**
 * Post content as a reader sees it: block comments and tags taken out, entities decoded, white
 * space collapsed. The plan shows what the post will say, not its serialized block markup.
 *
 * @param {*} value The content.
 * @return {*} The text, or the value as it was when it is not text.
 */
export function readableContent( value ) {
	if ( 'string' !== typeof value ) {
		return value;
	}
	const stripped = value
		.replace( /<!--[\s\S]*?-->/g, ' ' )
		.replace( /<(script|style)\b[\s\S]*?<\/\1>/gi, ' ' )
		.replace( /<[^>]*>/g, ' ' );
	const decoder = document.createElement( 'textarea' );
	decoder.innerHTML = stripped;
	return decoder.value.replace( /\s+/g, ' ' ).trim();
}

/**
 * A changed value as the plan shows it.
 *
 * @param {string} field The field.
 * @param {*}      value The value.
 * @return {string} The text.
 */
function changeValue( field, value ) {
	return shownValue(
		'post_content' === field ? readableContent( value ) : value
	);
}

/**
 * What a record changes, or why it fails: one line per field.
 *
 * @param {Object} props
 * @param {Object} props.row The record row.
 * @return {JSX.Element} The cell's content.
 */
function Changes( { row } ) {
	const lines = [
		...( row.errors ?? [] ).map( ( e ) => ( {
			key: `e-${ e.field ?? '' }-${ e.code }`,
			className: 'is-error',
			text: e.field
				? sprintf(
						/* translators: 1: a field, 2: why it failed. */
						__( '%1$s: %2$s', 'flux-importer' ),
						fieldLabel( e.field ),
						e.message
				  )
				: e.message,
		} ) ),
		...( row.changes ?? [] ).map( ( c ) => ( {
			key: `c-${ c.field }`,
			className: '',
			text: sprintf(
				/* translators: 1: a field, 2: its value now, 3: the value the import writes. */
				__( '%1$s: %2$s → %3$s', 'flux-importer' ),
				fieldLabel( c.field ),
				null === c.before ? '—' : changeValue( c.field, c.before ),
				changeValue( c.field, c.after )
			),
		} ) ),
		...( row.warnings ?? [] ).map( ( w, i ) => ( {
			key: `w-${ i }`,
			className: 'is-warning',
			text: w.field
				? sprintf(
						/* translators: 1: a field, 2: the warning. */
						__( '%1$s: %2$s', 'flux-importer' ),
						fieldLabel( w.field ),
						w.message
				  )
				: w.message,
		} ) ),
	];
	if ( 0 === lines.length ) {
		return <span className="description">—</span>;
	}
	return (
		<ul className="flux-imports-changes">
			{ lines.map( ( l ) => (
				<li key={ l.key } className={ l.className || undefined }>
					{ l.text }
				</li>
			) ) }
		</ul>
	);
}

/**
 * Whether a dry run is still checking records.
 *
 * @param {Object} job The dry run.
 * @return {boolean} Whether it is.
 */
export const isChecking = ( job ) =>
	'created' === job.status || 'running' === job.status;

/**
 * Whether a dry run stopped before its end: failed, paused or cancelled.
 *
 * @param {Object} job The dry run.
 * @return {boolean} Whether it did.
 */
export const isStopped = ( job ) =>
	[ 'failed', 'paused', 'cancelled' ].includes( job.status );

/**
 * Whether the job stopped for a reason a resume can't cure: the source has too few records
 * (`minRecords`), or no record has the job's `onlyKey` (WordPress Task 30), so the same file
 * fails the same way (EmDash's `FINAL_JOB_ERRORS`).
 *
 * @param {Object} job The job.
 * @return {boolean} Whether it did.
 */
export const isFinal = ( job ) =>
	[ 'TOO_FEW_RECORDS', 'KEY_NOT_FOUND' ].includes( job?.error?.code );

/**
 * The lead of a dry run that stopped, by its status.
 *
 * @param {Object} job The dry run.
 * @return {string} The line.
 */
function stoppedLead( job ) {
	const n = job.read ?? 0;
	if ( 'KEY_NOT_FOUND' === job.error?.code ) {
		return __(
			'No record in the file has this key, so nothing was imported. A file from a paged feed may hold only some of its pages.',
			'flux-importer'
		);
	}
	if ( isFinal( job ) ) {
		return __(
			'The source has fewer records than this import needs, so nothing was imported or removed.',
			'flux-importer'
		);
	}
	if ( 'paused' === job.status ) {
		return sprintf(
			/* translators: %s: a number of records. */
			_n(
				'The dry run is paused after %s record. Nothing is written.',
				'The dry run is paused after %s records. Nothing is written.',
				n,
				'flux-importer'
			),
			formatNumber( n )
		);
	}
	if ( 'cancelled' === job.status ) {
		return sprintf(
			/* translators: %s: a number of records. */
			_n(
				'The dry run was cancelled after %s record. Nothing is written.',
				'The dry run was cancelled after %s records. Nothing is written.',
				n,
				'flux-importer'
			),
			formatNumber( n )
		);
	}
	return sprintf(
		/* translators: %s: a number of records. */
		_n(
			'The dry run failed after %s record. Nothing is written.',
			'The dry run failed after %s records. Nothing is written.',
			n,
			'flux-importer'
		),
		formatNumber( n )
	);
}

/**
 * Why Run import is not offered yet, or null when it is.
 *
 * @param {Object} job The dry run.
 * @return {?string} The reason.
 */
export function planBlocked( job ) {
	if ( isChecking( job ) ) {
		return __( 'Wait for the dry run to finish.', 'flux-importer' );
	}
	if ( 'completed' !== job.status ) {
		return __( 'The dry run did not finish.', 'flux-importer' );
	}
	if ( 0 === job.read ) {
		return __(
			'Nothing to import: the source has no records the import can read.',
			'flux-importer'
		);
	}
	return null;
}

/**
 * The plan's first line: "Checking every record" while the dry run runs, then how many records
 * it read, or where it stopped.
 *
 * @param {Object}  props
 * @param {Object}  props.job     The dry run.
 * @param {Element} props.spinner Shown while it checks.
 * @return {JSX.Element} The line.
 */
export function PlanLead( { job, spinner = null } ) {
	if ( isChecking( job ) ) {
		return (
			<p className="flux-imports-plan__checking">
				{ spinner }
				{ sprintf(
					/* translators: %s: a number of records. */
					_n(
						'Checking every record (%s read). Nothing is written yet.',
						'Checking every record (%s read). Nothing is written yet.',
						job.read ?? 0,
						'flux-importer'
					),
					formatNumber( job.read ?? 0 )
				) }
			</p>
		);
	}
	if ( isStopped( job ) ) {
		return (
			<p className="flux-imports-plan__lead">{ stoppedLead( job ) }</p>
		);
	}
	return (
		<p className="flux-imports-plan__lead">
			{ sprintf(
				/* translators: %s: a number of records. */
				_n(
					'Dry run of %s record. Nothing is written yet.',
					'Dry run of %s records. Nothing is written yet.',
					job.read ?? 0,
					'flux-importer'
				),
				formatNumber( job.read ?? 0 )
			) }
		</p>
	);
}

/**
 * The plan: what the import would do in counts, then each record's action and changes. The
 * records are read once the dry run finished.
 *
 * @param {Object} props
 * @param {Object} props.job  The dry run.
 * @param {string} props.name The job's name, for a refusal.
 * @param {string} props.id   A prefix for the ids the plan's headings use.
 * @return {JSX.Element} The plan.
 */
export function Plan( { job, name, id = 'flux-imports-plan' } ) {
	const [ show, setShow ] = useState( 'all' );
	const [ rows, setRows ] = useState( {
		items: [],
		hasMore: false,
		total: 0,
	} );
	const [ loading, setLoading ] = useState( false );
	const [ problem, setProblem ] = useState( null );
	const reading = useRef( 0 );
	const firstNew = useRef( null );
	const checking = isChecking( job );

	// Only the answer to the last read counts: a slow one for another filter is dropped.
	const read = useCallback(
		async ( after, append ) => {
			const mine = ++reading.current;
			setLoading( true );
			try {
				const page = await listRecords( job.id, {
					after,
					show,
					limit: PAGE,
				} );
				if ( mine !== reading.current ) {
					return;
				}
				firstNew.current = append ? page.items[ 0 ]?.seq ?? null : null;
				setRows( ( prev ) => ( {
					items: append
						? [ ...prev.items, ...page.items ]
						: page.items,
					hasMore: page.hasMore,
					total: page.total,
				} ) );
				setProblem( null );
			} catch ( e ) {
				if ( mine === reading.current ) {
					setProblem( refusal( name, e ) );
				}
			} finally {
				if ( mine === reading.current ) {
					setLoading( false );
				}
			}
		},
		[ job.id, show, name ]
	);

	// Load more moves focus to the first row it read.
	useEffect( () => {
		if ( null === firstNew.current ) {
			return;
		}
		const seq = firstNew.current;
		firstNew.current = null;
		document
			.querySelector(
				`.flux-imports-plan__records [data-seq="${ seq }"]`
			)
			?.focus();
	}, [ rows ] );

	useEffect( () => {
		if ( ! checking ) {
			read( -1, false );
		}
		return () => {
			reading.current += 1;
		};
	}, [ read, checking ] );

	// A job of a template with children numbers its rows in slots: a record's children follow it.
	const slots = job.childSlots ?? 1;
	// Rows past the first pass (the missing phase's, the child step's) read no record: they get no number.
	const firstPass = ( job.read ?? Number.POSITIVE_INFINITY ) * slots;
	const lineOf = ( row ) => {
		if ( row.childMap ) {
			return sprintf(
				/* translators: 1: a child map's name, such as sessions, 2: the parent record's key. */
				__( '%1$s of %2$s', 'flux-importer' ),
				row.childMap,
				row.parentKey ?? ''
			);
		}
		if ( row.seq >= firstPass ) {
			return null;
		}
		return sprintf(
			/* translators: %s: the record's number in the source. */
			__( 'Record %s', 'flux-importer' ),
			formatNumber( Math.floor( row.seq / slots ) + 1 )
		);
	};
	const counters = job.counters ?? {};
	const tiles = TILES.filter( ( [ key ] ) => ( counters[ key ] ?? 0 ) > 0 );
	// Unchanged and filtered-out records write nothing: a plan of only those changes nothing.
	const changes = tiles.some(
		( [ key ] ) => 'unchanged' !== key && 'filtered' !== key
	);

	return (
		<>
			<section aria-labelledby={ `${ id }-counts` }>
				<h2
					id={ `${ id }-counts` }
					className="flux-imports-plan__heading"
				>
					{ __( 'What the import would do', 'flux-importer' ) }
				</h2>
				{ tiles.length > 0 ? (
					<ul className="flux-imports-plan__tiles">
						{ tiles.map( ( [ key, words ] ) => {
							const n = counters[ key ];
							return (
								<li
									key={ key }
									className={
										'failed' === key
											? 'is-error'
											: undefined
									}
								>
									<strong>{ formatNumber( n ) }</strong>{ ' ' }
									{ words( n ) }
								</li>
							);
						} ) }
					</ul>
				) : null }
				{ ! changes && 'completed' === job.status ? (
					<p className="flux-imports-plan__none">
						{ __( 'No changes', 'flux-importer' ) }
					</p>
				) : null }
			</section>
			<div role="alert" className="flux-imports-alerts">
				{ job.error ? (
					<div className="notice notice-error inline flux-imports-notice">
						<p>{ job.error.message }</p>
					</div>
				) : null }
				{ problem ? (
					<div className="notice notice-error inline flux-imports-notice">
						<p>{ problem }</p>
					</div>
				) : null }
			</div>
			{ checking ? null : (
				<>
					<div className="flux-imports-plan__filter">
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Show records', 'flux-importer' ) }
							value={ show }
							options={ SHOW() }
							onChange={ setShow }
						/>
					</div>
					<table className="wp-list-table widefat striped flux-imports-plan__records">
						<thead>
							<tr>
								<th scope="col" className="column-primary">
									{ __( 'Record', 'flux-importer' ) }
								</th>
								<th scope="col">
									{ __( 'Action', 'flux-importer' ) }
								</th>
								<th scope="col">
									{ __( 'Changes', 'flux-importer' ) }
								</th>
							</tr>
						</thead>
						<tbody>
							{ rows.items.map( ( row ) => (
								<tr
									key={ row.seq }
									className={
										row.childMap
											? 'is-expanded flux-imports-plan__child'
											: 'is-expanded'
									}
								>
									<td
										className="column-primary"
										data-seq={ row.seq }
										tabIndex={ -1 }
									>
										{ row.sourceKey ?? (
											<span className="description">
												{ __(
													'(no key)',
													'flux-importer'
												) }
											</span>
										) }
										{ lineOf( row ) ? (
											<>
												<br />
												<span className="description">
													{ lineOf( row ) }
												</span>
											</>
										) : null }
									</td>
									<td
										data-colname={ __(
											'Action',
											'flux-importer'
										) }
									>
										{ actionLabel( row ) }
									</td>
									<td
										data-colname={ __(
											'Changes',
											'flux-importer'
										) }
									>
										<Changes row={ row } />
									</td>
								</tr>
							) ) }
							{ 0 === rows.items.length && ! loading ? (
								<tr>
									<td colSpan={ 3 }>
										{ __(
											'No records match this filter.',
											'flux-importer'
										) }
									</td>
								</tr>
							) : null }
						</tbody>
					</table>
					<div className="flux-imports-plan__more">
						<span className="description">
							{ sprintf(
								/* translators: 1: rows shown, 2: rows in all. */
								__( '%1$s of %2$s', 'flux-importer' ),
								formatNumber( rows.items.length ),
								formatNumber( rows.total )
							) }
						</span>
						{ rows.hasMore ? (
							<Button
								variant="secondary"
								isBusy={ loading }
								aria-disabled={ loading || undefined }
								onClick={ () =>
									! loading &&
									read(
										rows.items[ rows.items.length - 1 ].seq,
										true
									)
								}
							>
								{ __( 'Load more', 'flux-importer' ) }
							</Button>
						) : null }
					</div>
				</>
			) }
		</>
	);
}
