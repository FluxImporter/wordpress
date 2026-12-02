import { Button, Modal, SelectControl, Spinner } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { listRecords, startJob } from './api.js';
import { stepToEnd } from './steps.js';
import { actionLabel, jobName, refusal, shownValue } from './words.js';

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
	[ 'conflict', ( n ) => _n( 'conflict', 'conflicts', n, 'flux-importer' ) ],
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
	{ value: 'filtered', label: __( 'Filtered out', 'flux-importer' ) },
];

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
						e.field,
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
				c.field,
				null === c.before ? '—' : shownValue( c.before ),
				shownValue( c.after )
			),
		} ) ),
		...( row.warnings ?? [] ).map( ( w, i ) => ( {
			key: `w-${ i }`,
			className: 'is-warning',
			text: w.field
				? sprintf(
						/* translators: 1: a field, 2: the warning. */
						__( '%1$s: %2$s', 'flux-importer' ),
						w.field,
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
 * Why Run import is not offered yet, or null when it is.
 *
 * @param {Object} job The dry run.
 * @return {?string} The reason.
 */
function blocked( job ) {
	if ( 'created' === job.status || 'running' === job.status ) {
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
 * A dry run's plan (EmDash's Preview step): what the import would do, record by record, with
 * Run import once the dry run finished with at least one record. A dry run that has not
 * finished is run from here first: nothing is written.
 *
 * @param {Object}   props
 * @param {Object}   props.dryRun    The dry run, as the list read it.
 * @param {Function} props.onClose   Closes the plan.
 * @param {Function} props.onStarted Called with the real job once it is started.
 * @return {JSX.Element} The dialog.
 */
export function PlanDialog( { dryRun, onClose, onStarted } ) {
	const [ job, setJob ] = useState( dryRun );
	const [ show, setShow ] = useState( 'all' );
	const [ rows, setRows ] = useState( {
		items: [],
		hasMore: false,
		total: 0,
	} );
	const [ loading, setLoading ] = useState( false );
	const [ problem, setProblem ] = useState( null );
	const [ starting, setStarting ] = useState( false );
	const [ said, setSaid ] = useState( '' );
	const startingNow = useRef( false );
	const reading = useRef( 0 );
	const firstNew = useRef( null );
	const unfinished = 'created' === job.status || 'running' === job.status;
	const name = jobName( job );

	// A dry run that has not finished is run to its end from here: it writes nothing.
	useEffect( () => {
		if ( ! unfinished ) {
			return;
		}
		let live = true;
		setSaid(
			__(
				'Checking every record. Nothing is written yet.',
				'flux-importer'
			)
		);
		( async () => {
			try {
				const { job: last, elsewhere } = await stepToEnd( job.id, {
					keepGoing: () => live,
					onStep: setJob,
				} );
				if ( ! live ) {
					return;
				}
				if ( elsewhere ) {
					setProblem(
						__(
							'Another window or process is running this dry run. Open its plan again in a moment.',
							'flux-importer'
						)
					);
				} else if ( last ) {
					setSaid(
						sprintf(
							/* translators: %s: a number of records. */
							_n(
								'The dry run checked %s record.',
								'The dry run checked %s records.',
								last.read ?? 0,
								'flux-importer'
							),
							formatNumber( last.read ?? 0 )
						)
					);
				}
			} catch ( e ) {
				if ( live ) {
					setProblem( refusal( name, e ) );
				}
			}
		} )();
		return () => {
			live = false;
		};
		// Started once, for the dry run this dialog opened on.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ job.id ] );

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
		if ( ! unfinished ) {
			read( -1, false );
		}
	}, [ read, unfinished ] );

	const reason = blocked( job );
	const counters = job.counters ?? {};

	const run = async () => {
		if ( startingNow.current ) {
			return;
		}
		startingNow.current = true;
		setStarting( true );
		setProblem( null );
		try {
			onStarted( await startJob( job.id ) );
		} catch ( e ) {
			setProblem( refusal( name, e ) );
			setStarting( false );
			startingNow.current = false;
		}
	};
	const tiles = TILES.filter( ( [ key ] ) => ( counters[ key ] ?? 0 ) > 0 );

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: the template's name. */
				__( 'Dry run of %s', 'flux-importer' ),
				name
			) }
			onRequestClose={ starting ? () => {} : onClose }
			className="flux-imports-dialog flux-imports-plan"
			size="large"
		>
			<div className="flux-imports-dialog__form">
				<p role="status" className="screen-reader-text">
					{ said }
				</p>
				{ unfinished ? (
					<p className="flux-imports-plan__checking">
						<Spinner />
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
				) : (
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
				) }
				<section aria-labelledby="flux-imports-plan-counts">
					<h2
						id="flux-imports-plan-counts"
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
					{ 0 === tiles.length && ! unfinished ? (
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
				{ unfinished ? null : (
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
									<tr key={ row.seq } className="is-expanded">
										<td
											className="column-primary"
											data-colname={ __(
												'Record',
												'flux-importer'
											) }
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
											<br />
											<span className="description">
												{ sprintf(
													/* translators: %s: the record's number in the source. */
													__(
														'Record %s',
														'flux-importer'
													),
													formatNumber( row.seq + 1 )
												) }
											</span>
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
											rows.items[ rows.items.length - 1 ]
												.seq,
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
				<div className="flux-imports-dialog__actions">
					{ reason ? (
						<p className="description flux-imports-plan__reason">
							{ reason }
						</p>
					) : null }
					<Button
						variant="tertiary"
						disabled={ starting }
						onClick={ onClose }
					>
						{ __( 'Close', 'flux-importer' ) }
					</Button>
					<Button
						variant="primary"
						isBusy={ starting }
						disabled={ null !== reason || starting }
						onClick={ run }
					>
						{ __( 'Run import', 'flux-importer' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}
