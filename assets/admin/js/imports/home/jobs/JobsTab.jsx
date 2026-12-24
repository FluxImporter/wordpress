import { Button, Modal } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, _nx, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { ListIcon } from '../../ui/icons.jsx';
import { RecordCounts } from '../../ui/RecordCounts.jsx';
import { EmptyState } from '../../ui/states.jsx';
import { isFinal } from '../../ui/Plan.jsx';
import { When } from '../../ui/When.jsx';
import { TabContent, TabSummary } from '../TabContent.jsx';
import {
	changeJob,
	createDryRun,
	downloadLog,
	getJob,
	listDryRuns,
	moreJobs,
	rerunInput,
} from './api.js';
import { PlanDialog } from './PlanDialog.jsx';
import { RollbackDialog } from './RollbackDialog.jsx';
import { useDriver } from './useDriver.js';
import { useList } from '../useList.js';
import {
	jobName,
	originLabel,
	refusal,
	statusLabel,
	UNFINISHED,
} from './words.js';

/** How often the list is read again while an import someone else runs is running. */
const POLL_MS = 5000;

/** The warnings a row lists open; the rest open from their count (a fetch can give 20). */
const ROW_WARNINGS = 2;

/**
 * Moves focus to the import's row (its name), or to the table when the row is gone.
 *
 * @param {number} id The import.
 */
function focusRow( id ) {
	const target =
		document.querySelector( `.flux-imports-jobs [data-job="${ id }"]` ) ??
		document.querySelector( '.flux-imports-jobs' );
	target?.focus();
}

const count = ( items, status ) =>
	items.filter( ( job ) => status === job.status ).length;

/** The statuses an import can be rolled back from (parity slice 7). */
const ENDED = [ 'completed', 'failed', 'cancelled' ];

/**
 * A row's name: the import's template, or "Rollback of" it for a rollback. A one-off import (the
 * wizard ran its draft without saving it) has no template to name.
 *
 * @param {Object} job The job.
 * @return {string} The name.
 */
function rowName( job ) {
	if ( 'rollback' !== job.kind ) {
		return jobName( job );
	}
	if ( '' === job.templateId ) {
		return __( 'Rollback of a one-off import', 'flux-importer' );
	}
	return sprintf(
		/* translators: %s: the name of the import a rollback undoes. */
		__( 'Rollback of %s', 'flux-importer' ),
		jobName( job )
	);
}

/**
 * A rollback's counts as the Records cell shows them: deleted, restored, brought back, kept.
 *
 * @param {Object} job The rollback job.
 * @return {Object} Counts by `RecordCounts` key.
 */
const rollbackCounts = ( job ) => ( {
	deleted: job.plan?.toDelete ?? 0,
	reverted: job.plan?.toRestore ?? 0,
	recovered: job.plan?.toBringBack ?? 0,
	kept: job.plan?.kept ?? 0,
} );

/**
 * How far a job that has not ended has got: records read, or a rollback's entries done.
 *
 * @param {Object} job The job.
 * @return {string} The words.
 */
function howFar( job ) {
	const read = job.read ?? 0;
	const total = job.recordTotal;
	if ( 'rollback' === job.kind ) {
		return sprintf(
			/* translators: 1: entries rolled back, 2: entries in all. */
			_n(
				'%1$s of %2$s entry',
				'%1$s of %2$s entries',
				total ?? 0,
				'flux-importer'
			),
			formatNumber( read ),
			formatNumber( total ?? 0 )
		);
	}
	return Number.isInteger( total )
		? sprintf(
				/* translators: 1: records read, 2: records in all. */
				_n(
					'%1$s of %2$s record read',
					'%1$s of %2$s records read',
					total,
					'flux-importer'
				),
				formatNumber( read ),
				formatNumber( total )
		  )
		: sprintf(
				/* translators: %s: a number of records. */
				_n(
					'%s record read',
					'%s records read',
					read,
					'flux-importer'
				),
				formatNumber( read )
		  );
}

/**
 * The Records cell: the counts, and while the job has not ended, how far it has read.
 *
 * @param {Object} props
 * @param {Object} props.job The job.
 * @return {JSX.Element} The cell's content.
 */
function Progress( { job } ) {
	const read = job.read ?? 0;
	const total = job.recordTotal;
	const unfinished = UNFINISHED.includes( job.status );
	// An import that has not ended and counted nothing yet shows only how far it has read.
	const counted = Object.values( job.counters ?? {} ).some( ( n ) => n > 0 );
	return (
		<>
			{ counted || ! unfinished ? (
				<RecordCounts
					counts={
						'rollback' === job.kind
							? rollbackCounts( job )
							: job.counters ?? {}
					}
					quiet={ [ 'unchanged' ] }
				/>
			) : null }
			{ unfinished ? (
				<span className="flux-imports-progress">
					{ Number.isInteger( total ) && total > 0 ? (
						<progress
							max={ total }
							value={ Math.min( read, total ) }
							aria-label={
								'rollback' === job.kind
									? __( 'Rollback progress', 'flux-importer' )
									: __( 'Records read', 'flux-importer' )
							}
						/>
					) : null }
					<span className="description">{ howFar( job ) }</span>
				</span>
			) : null }
		</>
	);
}

/**
 * Cancel the import {name}? Asked before an import stops for good.
 *
 * @param {Object}   props
 * @param {Object}   props.job       The import.
 * @param {boolean}  props.busy      Whether the cancel is under way.
 * @param {?string}  props.error     Why the last try failed, if it did.
 * @param {Function} props.onKeep    Keeps it.
 * @param {Function} props.onConfirm Cancels it.
 * @return {JSX.Element} The dialog.
 */
function ConfirmCancel( { job, busy, error, onKeep, onConfirm } ) {
	return (
		<Modal
			title={ sprintf(
				/* translators: %s: the import's name. */
				__( 'Cancel the import %s?', 'flux-importer' ),
				jobName( job )
			) }
			onRequestClose={ busy ? () => {} : onKeep }
			className="flux-admin flux-imports-dialog"
		>
			<div className="flux-imports-dialog__form">
				<p>
					{ __( 'Records already written stay.', 'flux-importer' ) }
				</p>
				{ 'schedule' === job.origin ? (
					<p>
						{ __(
							'Its schedule will be paused.',
							'flux-importer'
						) }
					</p>
				) : null }
				{ error ? (
					<div
						className="notice notice-error inline flux-imports-notice"
						role="alert"
					>
						<p>{ error }</p>
					</div>
				) : null }
				<div className="flux-imports-dialog__actions">
					<Button
						variant="tertiary"
						disabled={ busy }
						onClick={ onKeep }
					>
						{ __( 'Keep the import', 'flux-importer' ) }
					</Button>
					<Button
						variant="primary"
						isDestructive
						isBusy={ busy }
						onClick={ onConfirm }
					>
						{ __( 'Cancel the import', 'flux-importer' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}

/**
 * The imports' table (Jobs.dc.html): Import, Started, Status, Records and the row's actions.
 * An import that has not ended (one a request left mid-way included) offers Run, which runs it
 * from this page, and Cancel; a paused or failed one offers Resume. Run and Resume need the file
 * the import reads (`sourceStored`). An import that ended and kept a journal offers Roll back; a
 * rolled-back one says so, and offers Continue when its rollback failed. A rollback's row ("Rollback of …") offers Continue the rollback while
 * it has not finished. An import that ended and whose file is still its saved source's latest fetch (`staged`) offers Dry
 * run the whole file again (WordPress Task 30). Every row offers its log as CSV, and the failed records' log when records
 * failed (parity slice 12). Each row's name takes focus when an action removes the button that had it.
 *
 * @param {Object}   props
 * @param {Object[]} props.items      The imports and rollbacks.
 * @param {number[]} props.driving    The imports this page is running.
 * @param {?number}  props.working    The import an action is under way on.
 * @param {Function} props.onRun      Runs an import from the page.
 * @param {Function} props.onResume   Resumes a paused or failed import.
 * @param {Function} props.onCancel   Asks to cancel an import.
 * @param {Function} props.onRollback Opens the rollback dialog on an import.
 * @param {Function} props.onContinue Opens the rollback dialog on an unfinished rollback.
 * @param {Function} props.onRerun    Dry runs an import's whole file again.
 * @param {Function} props.onDownload Downloads a job's log: all records, or one status.
 * @return {JSX.Element} The table.
 */
function JobsTable( {
	items,
	driving,
	working,
	onRun,
	onResume,
	onCancel,
	onRollback,
	onContinue,
	onRerun,
	onDownload,
} ) {
	const col = {
		name: __( 'Import', 'flux-importer' ),
		started: __( 'Started', 'flux-importer' ),
		status: __( 'Status', 'flux-importer' ),
		records: __( 'Records', 'flux-importer' ),
		actions: __( 'Actions', 'flux-importer' ),
	};
	return (
		<table
			className="wp-list-table widefat striped flux-imports-jobs"
			tabIndex={ -1 }
		>
			<thead>
				<tr>
					<th scope="col" className="column-primary">
						{ col.name }
					</th>
					<th scope="col">{ col.started }</th>
					<th scope="col">{ col.status }</th>
					<th scope="col">{ col.records }</th>
					<th scope="col">
						<span className="screen-reader-text">
							{ col.actions }
						</span>
					</th>
				</tr>
			</thead>
			<tbody>
				{ items.map( ( job ) => {
					const name = rowName( job );
					const rollback = 'rollback' === job.kind;
					const running = driving.includes( job.id );
					const busy = running || working === job.id;
					const unfinished = UNFINISHED.includes( job.status );
					const stored = false !== job.sourceStored;
					const stopped =
						'paused' === job.status || 'failed' === job.status;
					// Too few records fails the same way again (EmDash's `FINAL_JOB_ERRORS`).
					const resumable =
						stopped && stored && ! rollback && ! isFinal( job );
					const rolledBack =
						! rollback && Boolean( job.rolledBackBy );
					// Its rollback, when listed, says whether it is done yet.
					const undoing = rolledBack
						? items.find( ( j ) => j.id === job.rolledBackBy )
						: null;
					// A rollback that stopped with an error waits for Continue.
					const rollbackFailed =
						Boolean( undoing ) && 'failed' === undoing.status;
					const rollingBack =
						Boolean( undoing ) &&
						UNFINISHED.includes( undoing.status );
					let badge = job.status;
					if ( rolledBack ) {
						badge = 'rolled-back';
						if ( rollingBack ) {
							badge = 'running';
						} else if ( rollbackFailed ) {
							badge = 'failed';
						}
					}
					// Its file is still its source's latest fetch (EmDash's `staged`).
					const canRerun =
						! rollback &&
						true === job.staged &&
						ENDED.includes( job.status );
					const canRollBack =
						! rollback &&
						! rolledBack &&
						true === job.journal &&
						ENDED.includes( job.status ) &&
						! busy;
					return (
						<tr key={ job.id } className="is-expanded">
							<td className="column-primary">
								<strong data-job={ job.id } tabIndex={ -1 }>
									{ name }
								</strong>
								<br />
								<span className="description">
									{ originLabel( job.origin ) }
								</span>
							</td>
							<td data-colname={ col.started }>
								{ job.startedAt || job.createdAt ? (
									<When
										iso={ job.startedAt || job.createdAt }
									/>
								) : (
									'—'
								) }
							</td>
							<td data-colname={ col.status }>
								<span
									className={ `flux-imports-badge is-${ badge }` }
								>
									{ rolledBack && rollingBack
										? __( 'Rolling back', 'flux-importer' )
										: null }
									{ rolledBack && rollbackFailed
										? __(
												'Rollback failed',
												'flux-importer'
										  )
										: null }
									{ rolledBack &&
									! rollingBack &&
									! rollbackFailed
										? __( 'Rolled back', 'flux-importer' )
										: null }
									{ rolledBack
										? null
										: statusLabel( job.status ) }
								</span>
								{ job.error?.message ? (
									<span className="description flux-imports-note is-error">
										{ job.error.message }
									</span>
								) : null }
								{ /* What the job was created with: a fetch's warnings (connectors.md D49), the publish warning (§2.18.5). */ }
								{ ( job.warnings ?? [] )
									.slice( 0, ROW_WARNINGS )
									.map( ( warning, i ) => (
										<span
											key={ i }
											className="description flux-imports-note is-warning"
										>
											{ warning }
										</span>
									) ) }
								{ ( job.warnings ?? [] ).length >
								ROW_WARNINGS ? (
									<details className="description flux-imports-note flux-imports-more-warnings">
										<summary>
											{ sprintf(
												/* translators: %d: how many more warnings the import has. */
												_n(
													'And %d more warning',
													'And %d more warnings',
													job.warnings.length -
														ROW_WARNINGS,
													'flux-importer'
												),
												job.warnings.length -
													ROW_WARNINGS
											) }
										</summary>
										{ job.warnings
											.slice( ROW_WARNINGS )
											.map( ( warning, i ) => (
												<span
													key={ i }
													className="flux-imports-note is-warning"
												>
													{ warning }
												</span>
											) ) }
									</details>
								) : null }
								{ ! stored &&
								! rollback &&
								! job.error?.message ? (
									<span className="description flux-imports-note">
										{ __(
											'The file this import reads is no longer stored.',
											'flux-importer'
										) }
									</span>
								) : null }
							</td>
							<td data-colname={ col.records }>
								<Progress job={ job } />
							</td>
							<td
								data-colname={ col.actions }
								className="flux-imports-jobs__actions"
							>
								{ unfinished &&
								! stopped &&
								stored &&
								! rollback ? (
									<Button
										variant="secondary"
										isBusy={ running }
										aria-disabled={ busy || undefined }
										aria-label={ sprintf(
											/* translators: %s: the import's name. */
											__( 'Run %s', 'flux-importer' ),
											name
										) }
										onClick={ () => ! busy && onRun( job ) }
									>
										{ running
											? __( 'Running…', 'flux-importer' )
											: __( 'Run', 'flux-importer' ) }
									</Button>
								) : null }
								{ resumable ? (
									<Button
										variant="secondary"
										aria-disabled={ busy || undefined }
										aria-label={ sprintf(
											/* translators: %s: the import's name. */
											__( 'Resume %s', 'flux-importer' ),
											name
										) }
										onClick={ () =>
											! busy && onResume( job )
										}
									>
										{ __( 'Resume', 'flux-importer' ) }
									</Button>
								) : null }
								{ rollback &&
								( unfinished || 'failed' === job.status ) ? (
									<Button
										variant="secondary"
										aria-label={ sprintf(
											/* translators: %s: the rollback's name, such as "Rollback of Products". */
											__(
												'Continue the rollback: %s',
												'flux-importer'
											),
											name
										) }
										onClick={ ( e ) =>
											onContinue( job, e.currentTarget )
										}
									>
										{ __(
											'Continue the rollback',
											'flux-importer'
										) }
									</Button>
								) : null }
								{ rollbackFailed ? (
									<Button
										variant="secondary"
										aria-label={ sprintf(
											/* translators: %s: the import's name. */
											__(
												'Continue rolling back %s',
												'flux-importer'
											),
											name
										) }
										onClick={ ( e ) =>
											onContinue(
												undoing,
												e.currentTarget
											)
										}
									>
										{ __(
											'Continue the rollback',
											'flux-importer'
										) }
									</Button>
								) : null }
								{ canRerun ? (
									<Button
										variant="secondary"
										isBusy={ working === job.id }
										aria-disabled={ busy || undefined }
										aria-label={ sprintf(
											/* translators: %s: the import's name. */
											__(
												'Dry run the whole file of %s again',
												'flux-importer'
											),
											name
										) }
										onClick={ () =>
											! busy && onRerun( job )
										}
									>
										{ __(
											'Dry run the whole file again',
											'flux-importer'
										) }
									</Button>
								) : null }
								<Button
									variant="tertiary"
									aria-disabled={
										working === job.id || undefined
									}
									aria-label={ sprintf(
										/* translators: %s: the import's name. */
										__(
											'Download the log of %s',
											'flux-importer'
										),
										name
									) }
									onClick={ () =>
										working !== job.id && onDownload( job )
									}
								>
									{ __( 'Download log', 'flux-importer' ) }
								</Button>
								{ job.counters?.failed > 0 ? (
									<Button
										variant="tertiary"
										aria-disabled={
											working === job.id || undefined
										}
										aria-label={ sprintf(
											/* translators: %s: the import's name. */
											__(
												'Download the failed records of %s',
												'flux-importer'
											),
											name
										) }
										onClick={ () =>
											working !== job.id &&
											onDownload( job, 'failed' )
										}
									>
										{ __(
											'Download failed records',
											'flux-importer'
										) }
									</Button>
								) : null }
								{ canRollBack ? (
									<Button
										variant="tertiary"
										isDestructive
										aria-label={ sprintf(
											/* translators: %s: the import's name. */
											__(
												'Roll back %s',
												'flux-importer'
											),
											name
										) }
										onClick={ ( e ) =>
											onRollback( job, e.currentTarget )
										}
									>
										{ __( 'Roll back', 'flux-importer' ) }
									</Button>
								) : null }
								{ ! rollback &&
								( unfinished || 'failed' === job.status ) ? (
									<Button
										variant="tertiary"
										isDestructive
										aria-disabled={
											working === job.id || undefined
										}
										aria-label={ sprintf(
											/* translators: %s: the import's name. */
											__( 'Cancel %s', 'flux-importer' ),
											name
										) }
										onClick={ () =>
											working !== job.id &&
											onCancel( job )
										}
									>
										{ __( 'Cancel', 'flux-importer' ) }
									</Button>
								) : null }
							</td>
						</tr>
					);
				} ) }
			</tbody>
		</table>
	);
}

/**
 * The dry runs, under the imports (Jobs.dc.html): one line that says they are not written to
 * the site, and the list when opened, each with View plan. Renders nothing without dry runs.
 *
 * @param {Object}   props
 * @param {Object}   props.list   The dry runs, from `useList`.
 * @param {Function} props.onView Opens a dry run's plan.
 * @return {JSX.Element|null} The section.
 */
function DryRuns( { list, onView } ) {
	if ( 'ready' !== list.status || 0 === list.items.length ) {
		return null;
	}
	return (
		<details className="flux-imports-dry-runs">
			<summary>
				<strong>
					{ sprintf(
						/* translators: %s: a number of dry runs. */
						__( 'Dry runs: %s', 'flux-importer' ),
						formatNumber( list.total )
					) }
				</strong>{ ' ' }
				<span className="description">
					{ __( 'Not written to the site.', 'flux-importer' ) }
				</span>
			</summary>
			<ul>
				{ list.items.map( ( job ) => (
					<li key={ job.id }>
						<span className="flux-imports-dry-runs__name">
							{ jobName( job ) }
						</span>
						<When iso={ job.createdAt } />
						<span
							className={ `flux-imports-badge is-${ job.status }` }
						>
							{ statusLabel( job.status ) }
						</span>
						<Button
							variant="secondary"
							className="flux-imports-dry-runs__view"
							data-dry-run={ job.id }
							aria-label={ sprintf(
								/* translators: %s: the template's name. */
								__( 'View plan of %s', 'flux-importer' ),
								jobName( job )
							) }
							onClick={ () => onView( job ) }
						>
							{ __( 'View plan', 'flux-importer' ) }
						</Button>
					</li>
				) ) }
			</ul>
		</details>
	);
}

/**
 * The Jobs tab (Jobs.dc.html; EmDash `home/jobs/JobsTab.tsx`): the summary line, the imports
 * newest first with Load more, each with its status, record counts and Run, Resume and Cancel
 * while it has not ended, and the dry runs below, each with its plan and Run import. The count
 * and the summary come from the list's `total`, never the page's length.
 *
 * @param {Object} props
 * @param {Object} props.list The imports, from `useList`.
 * @return {JSX.Element} The tab.
 */
export function JobsTab( { list } ) {
	const dryRuns = useList( listDryRuns );
	// The pages read with Load more, and whether the last one said more follow (null: none read).
	const [ extra, setExtra ] = useState( { items: [], hasMore: null } );
	const extraRead = useRef( 0 );
	// How many rows below the first page are wanted: Load more raises it, so a read of the first page meanwhile
	// reads the new page too. `focusAt` is the first new row's place, focused once a read brings it.
	const wanted = useRef( 0 );
	const focusAt = useRef( null );
	const focusAfter = useRef( null );
	const focusNew = useRef( null );
	const said = useRef( null );
	const [ loadingMore, setLoadingMore ] = useState( false );
	const [ working, setWorking ] = useState( null );
	const [ status, setStatus ] = useState( '' );
	const [ failure, setFailure ] = useState( null );
	const [ cancelling, setCancelling ] = useState( null );
	const [ cancelError, setCancelError ] = useState( null );
	const [ plan, setPlan ] = useState( null );
	const [ rollingBack, setRollingBack ] = useState( null );
	// The button that opened the rollback dialog, which gets focus back when the dialog closes.
	const opener = useRef( null );
	const refreshJobs = list.refresh ?? list.retry;
	const refreshDryRuns = dryRuns.refresh;
	const refresh = useCallback( () => {
		refreshJobs();
		refreshDryRuns();
	}, [ refreshJobs, refreshDryRuns ] );
	const { latest, driving, drive, stop } = useDriver( refresh );

	// What the page drove last is newer than the list until the list is read again.
	const merge = ( job ) =>
		latest[ job.id ] &&
		( latest[ job.id ].updatedAt ?? '' ) >= ( job.updatedAt ?? '' )
			? { ...job, ...latest[ job.id ] }
			: job;
	const firstIds = new Set( list.items.map( ( j ) => j.id ) );
	const items = [
		...list.items,
		...extra.items.filter( ( j ) => ! firstIds.has( j.id ) ),
	].map( merge );
	// More follow when the last page read said so; before Load more, when the first page is not
	// all of them.
	const hasMore =
		null === extra.hasMore ? list.items.length < list.total : extra.hasMore;

	const firstLast = list.items[ list.items.length - 1 ]?.id;

	// The rows below the first page, read from its last row until `want` of them or the end. Only the latest read
	// counts; it resolves with the rows, or null when a later one took over, even when it failed: an older read's
	// failure must not clear the focus a later Load more is waiting to give.
	const readExtra = useCallback( async ( from, want ) => {
		const mine = ++extraRead.current;
		let rows = [];
		let more = true;
		let cursor = from;
		while ( more && rows.length < want ) {
			let page;
			try {
				page = await moreJobs( cursor );
			} catch ( e ) {
				if ( mine !== extraRead.current ) {
					return null;
				}
				throw e;
			}
			const got = page.items ?? [];
			rows = [ ...rows, ...got ];
			more = Boolean( page.hasMore ) && got.length > 0;
			cursor = got[ got.length - 1 ]?.id ?? cursor;
		}
		if ( mine !== extraRead.current ) {
			return null;
		}
		wanted.current = rows.length;
		setExtra( { items: rows, hasMore: more } );
		if ( null !== focusAt.current ) {
			focusNew.current = rows[ focusAt.current ]?.id ?? null;
			focusAt.current = null;
		}
		return rows;
	}, [] );

	// When the first page is read again, the pages below it are read again from its last row to the depth wanted, so
	// a job that slid between them is not lost and their statuses are new.
	useEffect( () => {
		if ( 0 === wanted.current || undefined === firstLast ) {
			return;
		}
		readExtra( firstLast, wanted.current ).catch( () => {
			// The latest read failed after it took over a Load more: its row is not focused by a later read.
			focusAt.current = null;
		} );
		// Read again only when the first page changes.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ list.items ] );

	// Another request (a schedule, WP-CLI) may be running an import: read the list again while
	// one this page doesn't run is running, and the page is in view. One waiting to start moves
	// only when something runs it, so it is not polled.
	const others = items.some(
		( j ) => 'running' === j.status && ! driving.includes( j.id )
	);
	useEffect( () => {
		if ( ! others ) {
			return undefined;
		}
		const timer = setInterval( () => {
			if ( ! document.hidden ) {
				refreshJobs();
			}
		}, POLL_MS );
		return () => clearInterval( timer );
	}, [ others, refreshJobs ] );

	// An action that ends an import removes its own buttons: focus goes to the row once they
	// are gone, if it was lost with them. Load more focuses the first row it read.
	useEffect( () => {
		const id = focusAfter.current;
		if ( null !== id ) {
			const row = items.find( ( j ) => j.id === id );
			const live =
				row &&
				( UNFINISHED.includes( row.status ) ||
					driving.includes( id ) ||
					working === id );
			if ( ! live ) {
				focusAfter.current = null;
				const doc = said.current?.ownerDocument;
				const active = doc?.activeElement;
				if ( ! active || active === doc.body ) {
					focusRow( id );
				}
			}
		}
		if ( null !== focusNew.current ) {
			const first = focusNew.current;
			focusNew.current = null;
			focusRow( first );
		}
	} );

	// A link to one import (`&job=`, from a schedule's run log or a run email) focuses its row once
	// the list shows it.
	const linked = useRef(
		Number( new URLSearchParams( window.location.search ).get( 'job' ) ) ||
			null
	);
	useEffect( () => {
		const id = linked.current;
		if ( null === id || ! items.some( ( j ) => j.id === id ) ) {
			return;
		}
		linked.current = null;
		const target = document.querySelector(
			`.flux-imports-jobs [data-job="${ id }"]`
		);
		target?.scrollIntoView?.( { block: 'center' } );
		target?.focus();
	} );

	// WordPress Task 31: "Re-import this post" (the post's import meta box) starts a dry run and
	// links here with `&plan=`, which opens its plan once. The parameter goes from the address, so
	// a reload doesn't open it again.
	useEffect( () => {
		const url = new URL( window.location.href );
		if ( ! url.searchParams.has( 'plan' ) ) {
			return;
		}
		const id = Number( url.searchParams.get( 'plan' ) );
		url.searchParams.delete( 'plan' );
		window.history.replaceState( window.history.state, '', url.toString() );
		const notFound = __(
			'The dry run to open was not found. The Jobs tab lists the dry runs still kept.',
			'flux-importer'
		);
		if ( ! id ) {
			setFailure( notFound );
			return;
		}
		let live = true;
		getJob( id ).then(
			( job ) => {
				if ( ! live ) {
					return;
				}
				if ( job?.dryRun ) {
					setPlan( job );
				} else {
					setFailure( notFound );
				}
			},
			() => live && setFailure( notFound )
		);
		return () => {
			live = false;
		};
	}, [] );

	const run = async ( job, before = null ) => {
		setStatus( '' );
		setFailure( null );
		focusAfter.current = job.id;
		if ( before ) {
			setWorking( job.id );
			try {
				await before();
			} catch ( e ) {
				setFailure( refusal( jobName( job ), e ) );
				refresh();
				return;
			} finally {
				setWorking( ( w ) => ( w === job.id ? null : w ) );
			}
		}
		try {
			const ended = await drive( job.id );
			if ( ended?.elsewhere ) {
				setStatus(
					sprintf(
						/* translators: %s: the import's name. */
						__(
							'Another process is running %s. The list shows how far it got.',
							'flux-importer'
						),
						jobName( job )
					)
				);
			} else if ( ended ) {
				setStatus(
					sprintf(
						/* translators: 1: the import's name, 2: its status, such as "Completed". */
						__( '%1$s: %2$s.', 'flux-importer' ),
						jobName( job ),
						statusLabel( ended.status )
					)
				);
			}
		} catch ( e ) {
			setFailure( refusal( jobName( job ), e ) );
			refresh();
		}
	};

	// WordPress Task 30: a dry run of the file the import read, opened in its plan, which runs it
	// to its end and offers Run import (EmDash: the Run screen).
	const rerun = async ( job ) => {
		if ( working === job.id ) {
			return;
		}
		setStatus( '' );
		setFailure( null );
		setWorking( job.id );
		try {
			const input = rerunInput( await getJob( job.id ) );
			if ( null === input ) {
				// The list said the import has a source; one without is a stale row.
				throw { code: 'no_staged_file' };
			}
			const dry = await createDryRun( input );
			refreshDryRuns();
			setPlan( dry );
		} catch ( e ) {
			setFailure( refusal( jobName( job ), e ) );
			refreshJobs();
		} finally {
			setWorking( ( w ) => ( w === job.id ? null : w ) );
		}
	};

	// Parity slice 12: the job's log as CSV, saved as the file the server names.
	const download = async ( job, only ) => {
		if ( working === job.id ) {
			return;
		}
		setStatus( '' );
		setFailure( null );
		setWorking( job.id );
		try {
			await downloadLog( job.id, only );
		} catch ( e ) {
			setFailure( refusal( jobName( job ), e ) );
		} finally {
			setWorking( ( w ) => ( w === job.id ? null : w ) );
		}
	};

	const loadMore = async () => {
		if ( undefined === firstLast ) {
			return;
		}
		setLoadingMore( true );
		setFailure( null );
		const shown = extra.items.length;
		wanted.current = shown + 1;
		focusAt.current = shown;
		try {
			await readExtra( firstLast, wanted.current );
		} catch ( e ) {
			wanted.current = shown;
			focusAt.current = null;
			setFailure(
				e?.message || __( 'Something went wrong.', 'flux-importer' )
			);
		} finally {
			setLoadingMore( false );
		}
	};

	const confirmCancel = async () => {
		const job = cancelling;
		if ( working === job.id ) {
			return;
		}
		setWorking( job.id );
		setCancelError( null );
		try {
			await changeJob( job.id, 'cancel' );
			// The page stops running it: the step under way ends, and says nothing more.
			stop( job.id );
			focusAfter.current = job.id;
			setCancelling( null );
			setStatus(
				sprintf(
					/* translators: %s: the import's name. */
					__( 'Cancelled %s.', 'flux-importer' ),
					jobName( job )
				)
			);
		} catch ( e ) {
			setCancelError( refusal( jobName( job ), e ) );
		} finally {
			setWorking( ( w ) => ( w === job.id ? null : w ) );
			refresh();
		}
	};

	const running = count( items, 'running' );
	const failed = count( items, 'failed' );

	return (
		<>
			<p
				role="status"
				className="flux-imports-toolbar__status"
				ref={ said }
			>
				{ status }
			</p>
			<div role="alert" className="flux-imports-alerts">
				{ failure ? (
					<div className="notice notice-error inline flux-imports-notice">
						<p>{ failure }</p>
					</div>
				) : null }
			</div>
			<TabContent
				list={ list }
				loadingLabel={ __( 'Loading the imports', 'flux-importer' ) }
				failedTitle={ __(
					'Imports could not be loaded.',
					'flux-importer'
				) }
				empty={
					<EmptyState
						icon={ <ListIcon /> }
						title={ __( 'No imports yet', 'flux-importer' ) }
						text={ __(
							'Bring in a CSV, JSON, XML or Excel file, or a URL feed. Every run shows up here.',
							'flux-importer'
						) }
					/>
				}
				summary={
					<TabSummary
						lead={ sprintf(
							/* translators: %s: a number of imports. */
							_n(
								'%s import',
								'%s imports',
								list.total,
								'flux-importer'
							),
							formatNumber( list.total )
						) }
						rest={ [
							running > 0
								? sprintf(
										/* translators: %s: a number of imports. */
										_nx(
											'%s running',
											'%s running',
											running,
											'imports',
											'flux-importer'
										),
										formatNumber( running )
								  )
								: '',
							failed > 0
								? sprintf(
										/* translators: %s: a number of imports. */
										_nx(
											'%s failed',
											'%s failed',
											failed,
											'imports',
											'flux-importer'
										),
										formatNumber( failed )
								  )
								: '',
						] }
					/>
				}
			>
				<JobsTable
					items={ items }
					driving={ driving }
					working={ working }
					onRun={ ( job ) => run( job ) }
					onResume={ ( job ) =>
						run( job, () => changeJob( job.id, 'resume' ) )
					}
					onCancel={ ( job ) => {
						setCancelError( null );
						setCancelling( job );
					} }
					onRollback={ ( job, button ) => {
						setStatus( '' );
						setFailure( null );
						opener.current = button;
						setRollingBack( { kind: 'start', job } );
					} }
					onRerun={ rerun }
					onDownload={ download }
					onContinue={ ( job, button ) => {
						setStatus( '' );
						setFailure( null );
						opener.current = button;
						// A rollback has its import's template: its name is the import's.
						setRollingBack( {
							kind: 'continue',
							job,
							name: jobName( job ),
						} );
					} }
				/>
				{ hasMore ? (
					<div className="flux-imports-more">
						<span className="description">
							{ sprintf(
								/* translators: 1: imports shown, 2: imports in all. */
								__( '%1$s of %2$s', 'flux-importer' ),
								formatNumber( items.length ),
								formatNumber( list.total )
							) }
						</span>
						<Button
							variant="secondary"
							isBusy={ loadingMore }
							aria-disabled={ loadingMore || undefined }
							onClick={ () => ! loadingMore && loadMore() }
						>
							{ __( 'Load more', 'flux-importer' ) }
						</Button>
					</div>
				) : null }
			</TabContent>
			<DryRuns list={ dryRuns } onView={ setPlan } />
			{ cancelling ? (
				<ConfirmCancel
					job={ cancelling }
					busy={ working === cancelling.id }
					error={ cancelError }
					onKeep={ () => setCancelling( null ) }
					onConfirm={ confirmCancel }
				/>
			) : null }
			{ rollingBack ? (
				<RollbackDialog
					target={ rollingBack }
					onChanged={ refresh }
					onClose={ ( gone ) => {
						const id = rollingBack.job.id;
						const button = opener.current;
						opener.current = null;
						setRollingBack( null );
						refresh();
						// Focus goes back to the button that opened the dialog, or to its row when a
						// rollback took the button away.
						setTimeout( () => {
							if ( ! gone && button?.isConnected ) {
								button.focus();
							} else {
								focusRow( id );
							}
						} );
					} }
				/>
			) : null }
			{ plan ? (
				<PlanDialog
					dryRun={ plan }
					onClose={ () => {
						setPlan( null );
						refreshDryRuns();
					} }
					onStarted={ ( job ) => {
						setPlan( null );
						refresh();
						run( job );
					} }
				/>
			) : null }
		</>
	);
}
