import { Button, Modal, Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { pageData } from '../../api.js';
import { formatNumber } from '../../ui/format.js';
import { changeJob, rollbackJob } from './api.js';
import { stepToEnd } from './steps.js';
import { jobName, refusal } from './words.js';

/**
 * The summary's tiles (Rollback.dc.html): each count's words and where its entries came from.
 * A count of zero is not shown.
 */
const TILES = [
	{
		key: 'toDelete',
		words: ( n ) => _n( 'to delete', 'to delete', n, 'flux-importer' ),
		// With the Trash turned off (EMPTY_TRASH_DAYS 0) a deleted post is gone for good too.
		hint: () =>
			pageData().trashOn
				? __(
						'Created by this import. Posts go to the Trash; images and files it stored are deleted for good.',
						'flux-importer'
				  )
				: __(
						'Created by this import. The Trash is turned off on this site, so posts are deleted for good, with images and files it stored.',
						'flux-importer'
				  ),
	},
	{
		key: 'toRestore',
		words: ( n ) => _n( 'to restore', 'to restore', n, 'flux-importer' ),
		hint: () => __( 'Updated by this import', 'flux-importer' ),
	},
	{
		key: 'toBringBack',
		words: ( n ) =>
			_n( 'to bring back', 'to bring back', n, 'flux-importer' ),
		hint: () =>
			__( 'Moved to Trash or unpublished by it', 'flux-importer' ),
	},
	{
		key: 'kept',
		words: ( n ) => _n( 'kept', 'kept', n, 'flux-importer' ),
		hint: () => __( 'Edited since, locked or failed', 'flux-importer' ),
	},
];

/** The progress lines: what is done of each kind the dry rollback counted. */
const DONE = [
	[ 'toDelete', () => __( 'Deleted', 'flux-importer' ) ],
	[ 'toRestore', () => __( 'Restored', 'flux-importer' ) ],
	[ 'toBringBack', () => __( 'Brought back', 'flux-importer' ) ],
];

const EMPTY = { toDelete: 0, toRestore: 0, toBringBack: 0, kept: 0, gone: 0 };

const changesOf = ( plan ) => plan.toDelete + plan.toRestore + plan.toBringBack;

/**
 * Rolling back an import (Rollback.dc.html; EmDash `RollbackDialog`): a dry rollback stepped to
 * its end while the dialog says it is checking, a summary of what the rollback would do, then the
 * real rollback stepped with its progress. `target.kind` `continue` picks up an unfinished
 * rollback: resumed first when paused or failed. Closing stops this window's stepping; the
 * scheduler's tick carries the rollback on in the background (WordPress Ruling 31). A rollback
 * that would change nothing offers only Close. The dialog's parts change in place, so focus stays
 * where it was.
 *
 * @param {Object}   props
 * @param {Object}   props.target    `{kind: 'start', job}` (the import) or `{kind: 'continue',
 *                                   job, name}` (the rollback, and its import's name).
 * @param {Function} props.onClose   Closes it, told whether the button that opened it is gone (a
 *                                   rollback was started, or the continued one finished).
 * @param {Function} props.onChanged Called when the rollback starts or ends, to read the list again.
 * @return {JSX.Element} The dialog.
 */
export function RollbackDialog( { target, onClose, onChanged } ) {
	const name =
		'continue' === target.kind ? target.name : jobName( target.job );
	const [ phase, setPhase ] = useState(
		'continue' === target.kind ? 'rolling' : 'checking'
	);
	const [ plan, setPlan ] = useState( null );
	const [ rollback, setRollback ] = useState(
		'continue' === target.kind ? target.job : null
	);
	const [ problem, setProblem ] = useState( null );
	const [ said, setSaid ] = useState( '' );
	const [ submitting, setSubmitting ] = useState( false );
	const submitted = useRef( false );
	const started = useRef( false );
	const live = useRef( true );
	const closeButton = useRef( null );

	useEffect( () => {
		live.current = true;
		return () => {
			live.current = false;
		};
	}, [] );

	/**
	 * Steps a rollback job to its end, showing each step; resolves with the last answer, or null
	 * when the dialog closed or another process kept it.
	 *
	 * @param {number} id The rollback job.
	 * @return {Promise<?Object>} The job at its end.
	 */
	const drive = async ( id ) => {
		const { job, elsewhere, stopped } = await stepToEnd( id, {
			keepGoing: () => live.current,
			onStep: setRollback,
		} );
		if ( stopped || ! live.current ) {
			return null;
		}
		if ( elsewhere ) {
			setProblem(
				__(
					'Another window or process is running this rollback. Its row in Jobs shows how far it got.',
					'flux-importer'
				)
			);
			return null;
		}
		return job;
	};
	const fail = ( e ) => {
		if ( live.current ) {
			setProblem( refusal( name, e ) );
		}
	};

	const finish = ( job ) => {
		if ( ! job ) {
			return;
		}
		setRollback( job );
		if ( 'completed' === job.status ) {
			setPhase( 'done' );
			setSaid( __( 'Rollback finished.', 'flux-importer' ) );
		} else {
			setProblem(
				job.error?.message ||
					__(
						'The rollback stopped before it finished.',
						'flux-importer'
					)
			);
		}
		onChanged();
	};

	// Opened on an import: a dry rollback counts what the rollback would do. Opened on an
	// unfinished rollback: it is resumed when stopped, then stepped on.
	useEffect( () => {
		( async () => {
			try {
				if ( 'continue' === target.kind ) {
					const stopped = [ 'paused', 'failed' ].includes(
						target.job.status
					);
					if ( stopped ) {
						await changeJob( target.job.id, 'resume' );
					}
					setSaid( __( 'Rolling back…', 'flux-importer' ) );
					finish( await drive( target.job.id ) );
					return;
				}
				setSaid(
					__(
						'Checking what a rollback would change…',
						'flux-importer'
					)
				);
				const dry = await rollbackJob( target.job.id, true );
				const last = await drive( dry.id );
				if ( ! last ) {
					return;
				}
				if ( 'completed' !== last.status ) {
					setProblem(
						last.error?.message ||
							__(
								'The check stopped before it finished.',
								'flux-importer'
							)
					);
					return;
				}
				const counted = { ...EMPTY, ...( last.plan ?? {} ) };
				setPlan( counted );
				setPhase( 'ready' );
				setSaid(
					sprintf(
						/* translators: %s: a number of entries. */
						_n(
							'A dry rollback found %s entry.',
							'A dry rollback found %s entries.',
							changesOf( counted ) + counted.kept + counted.gone,
							'flux-importer'
						),
						formatNumber(
							changesOf( counted ) + counted.kept + counted.gone
						)
					)
				);
			} catch ( e ) {
				fail( e );
			}
		} )();
		// Once, for the job this dialog opened on.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );

	const confirm = async () => {
		if ( submitted.current ) {
			return;
		}
		submitted.current = true;
		setSubmitting( true );
		setProblem( null );
		let real = null;
		try {
			real = await rollbackJob( target.job.id, false );
			started.current = true;
			setRollback( real );
			setPhase( 'rolling' );
			setSaid(
				sprintf(
					/* translators: %s: the import's name. */
					__( 'Rolling back %s.', 'flux-importer' ),
					name
				)
			);
			onChanged();
			finish( await drive( real.id ) );
		} catch ( e ) {
			fail( e );
			// Refused before a rollback existed: it may be tried again.
			submitted.current = null !== real;
		} finally {
			if ( live.current ) {
				setSubmitting( false );
			}
		}
	};

	const asking = 'checking' === phase || 'ready' === phase;
	const count = plan ? changesOf( plan ) : 0;
	// Nothing to roll back: the summary is all there is.
	const nothing = 'ready' === phase && 0 === count;
	const closing = ! asking || nothing;

	// Confirming, or a check that finds nothing to change, replaces the buttons: focus, lost with
	// the one that had it, goes to Close.
	useEffect( () => {
		if ( ! closing ) {
			return;
		}
		const doc = closeButton.current?.ownerDocument;
		if ( ! doc?.activeElement || doc.activeElement === doc.body ) {
			closeButton.current?.focus();
		}
	}, [ closing ] );
	const title = asking
		? sprintf(
				/* translators: %s: the import's name. */
				__( 'Roll back %s?', 'flux-importer' ),
				name
		  )
		: sprintf(
				/* translators: %s: the import's name. */
				__( 'Rolling back %s', 'flux-importer' ),
				name
		  );
	const close = () => onClose( started.current || 'done' === phase );

	return (
		<Modal
			title={ title }
			onRequestClose={ close }
			className="flux-admin flux-imports-dialog flux-imports-rollback"
		>
			<div className="flux-imports-dialog__form">
				<p role="status" className="screen-reader-text">
					{ said }
				</p>
				<div className="flux-imports-rollback__body">
					{ 'checking' === phase ? (
						<p className="flux-imports-plan__checking">
							<Spinner />
							{ __(
								'Checking what a rollback would change…',
								'flux-importer'
							) }
						</p>
					) : null }
					{ 'ready' === phase ? (
						<Summary
							plan={ plan }
							scheduled={ Boolean( target.job.scheduleId ) }
						/>
					) : null }
					{ 'rolling' === phase || 'done' === phase ? (
						<Progress job={ rollback } plan={ plan } />
					) : null }
					{ 'rolling' === phase ? (
						<p className="description">
							{ __(
								'You can close this. The rollback keeps running and shows in Jobs.',
								'flux-importer'
							) }
						</p>
					) : null }
					{ 'done' === phase ? (
						<p>{ __( 'Rollback finished.', 'flux-importer' ) }</p>
					) : null }
				</div>
				<div role="alert" className="flux-imports-alerts">
					{ problem ? (
						<div className="notice notice-error inline flux-imports-notice">
							<p>{ problem }</p>
						</div>
					) : null }
				</div>
				<div className="flux-imports-dialog__actions">
					{ asking && ! nothing ? (
						<>
							<Button variant="tertiary" onClick={ close }>
								{ 'checking' === phase
									? __( 'Cancel', 'flux-importer' )
									: __( 'Keep the import', 'flux-importer' ) }
							</Button>
							<Button
								variant="primary"
								isDestructive
								isBusy={ submitting }
								aria-disabled={
									'ready' !== phase || submitting || undefined
								}
								onClick={ () => 'ready' === phase && confirm() }
							>
								{ 'ready' === phase
									? sprintf(
											/* translators: %s: a number of entries. */
											_n(
												'Roll back %s entry',
												'Roll back %s entries',
												count,
												'flux-importer'
											),
											formatNumber( count )
									  )
									: __( 'Roll back', 'flux-importer' ) }
							</Button>
						</>
					) : (
						<Button
							variant="secondary"
							ref={ closeButton }
							onClick={ close }
						>
							{ __( 'Close', 'flux-importer' ) }
						</Button>
					) }
				</div>
			</div>
		</Modal>
	);
}

/**
 * What the dry rollback found: the counts that are not zero, the entries already gone, why some
 * are kept, and the schedule the rollback pauses.
 *
 * @param {Object}  props
 * @param {Object}  props.plan      The dry rollback's counts.
 * @param {boolean} props.scheduled Whether a schedule ran the import.
 * @return {JSX.Element} The summary.
 */
function Summary( { plan, scheduled } ) {
	const changes = changesOf( plan );
	const found = changes + plan.kept + plan.gone;
	const tiles = TILES.filter( ( t ) => plan[ t.key ] > 0 );
	return (
		<>
			{ 0 === changes + plan.kept ? (
				<p>
					{ __(
						'The rollback has no entries to change.',
						'flux-importer'
					) }
				</p>
			) : (
				<p>
					{ sprintf(
						/* translators: %s: a number of entries. */
						_n(
							'A dry rollback found %s entry.',
							'A dry rollback found %s entries.',
							found,
							'flux-importer'
						),
						formatNumber( found )
					) }{ ' ' }
					{ sprintf(
						/* translators: %s: a number of entries. */
						_n(
							'%s will change.',
							'%s will change.',
							changes,
							'flux-importer'
						),
						formatNumber( changes )
					) }
				</p>
			) }
			{ tiles.length > 0 ? (
				<ul className="flux-imports-rollback__tiles">
					{ tiles.map( ( t ) => (
						<li
							key={ t.key }
							className={ `flux-imports-rollback__tile is-${ t.key.toLowerCase() }` }
						>
							<strong>{ formatNumber( plan[ t.key ] ) }</strong>{ ' ' }
							<span className="flux-imports-rollback__words">
								{ t.words( plan[ t.key ] ) }
							</span>
							<span className="description">{ t.hint() }</span>
						</li>
					) ) }
				</ul>
			) : null }
			{ plan.gone > 0 ? (
				<p>
					{ sprintf(
						/* translators: %s: a number of entries. */
						_n(
							'%s entry is already gone.',
							'%s entries are already gone.',
							plan.gone,
							'flux-importer'
						),
						formatNumber( plan.gone )
					) }
				</p>
			) : null }
			{ plan.kept > 0 ? (
				<div className="notice notice-warning inline flux-imports-notice">
					<p>
						{ sprintf(
							/* translators: %s: a number of entries. */
							_n(
								'%s entry was edited since the import, is locked or failed. It is kept as it is.',
								'%s entries were edited since the import, are locked or failed. They are kept as they are.',
								plan.kept,
								'flux-importer'
							),
							formatNumber( plan.kept )
						) }
					</p>
				</div>
			) : null }
			{ scheduled ? (
				<p>{ __( 'Its schedule will be paused.', 'flux-importer' ) }</p>
			) : null }
		</>
	);
}

/**
 * The rollback stepped: "8 of 13 entries", and each kind's progress when the dry rollback counted
 * them.
 *
 * @param {Object}  props
 * @param {?Object} props.job  The rollback job, as the last step answered.
 * @param {?Object} props.plan The dry rollback's counts; null for a continued rollback.
 * @return {JSX.Element} The progress.
 */
function Progress( { job, plan } ) {
	const total = job?.recordTotal ?? 0;
	const done = Math.min( job?.read ?? 0, total );
	const now = { ...EMPTY, ...( job?.plan ?? {} ) };
	const lines = DONE.filter( ( [ key ] ) =>
		plan ? plan[ key ] > 0 : now[ key ] > 0
	).map( ( [ key, label ] ) => ( {
		key,
		label: label(),
		value: plan
			? sprintf(
					/* translators: 1: entries done, 2: entries to do. */
					__( '%1$s of %2$s', 'flux-importer' ),
					formatNumber( Math.min( now[ key ], plan[ key ] ) ),
					formatNumber( plan[ key ] )
			  )
			: formatNumber( now[ key ] ),
	} ) );
	if ( ( plan ? plan.kept : now.kept ) > 0 ) {
		lines.push( {
			key: 'kept',
			label: __( 'Kept', 'flux-importer' ),
			value: formatNumber( now.kept ),
		} );
	}
	const meter = sprintf(
		/* translators: 1: entries done, 2: entries in all. */
		_n(
			'%1$s of %2$s entry',
			'%1$s of %2$s entries',
			total,
			'flux-importer'
		),
		formatNumber( done ),
		formatNumber( total )
	);
	return (
		<>
			<p className="flux-imports-rollback__meter">
				{ total > 0 ? (
					<progress
						max={ total }
						value={ done }
						aria-label={ __(
							'Rollback progress',
							'flux-importer'
						) }
					/>
				) : null }
				<span>{ meter }</span>
			</p>
			{ lines.length > 0 ? (
				<ul className="flux-imports-rollback__done">
					{ lines.map( ( l ) => (
						<li
							key={ l.key }
							className="flux-imports-rollback__line"
						>
							<span>{ l.label }</span>
							<span>{ l.value }</span>
						</li>
					) ) }
				</ul>
			) : null }
		</>
	);
}
