import { Button, Modal } from '@wordpress/components';
import { useCallback, useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { ListIcon } from '../../ui/icons.jsx';
import { RecordCounts } from '../../ui/RecordCounts.jsx';
import { EmptyState } from '../../ui/states.jsx';
import { When } from '../../ui/When.jsx';
import { TabContent, TabSummary } from '../TabContent.jsx';
import { changeJob, listDryRuns, moreJobs } from './api.js';
import { PlanDialog } from './PlanDialog.jsx';
import { useDriver } from './useDriver.js';
import { useList } from '../useList.js';
import {
	jobName,
	originLabel,
	refusal,
	statusLabel,
	UNFINISHED,
} from './words.js';

/** How often the list is read again while an import someone else drives has not ended. */
const POLL_MS = 5000;

const count = ( items, status ) =>
	items.filter( ( job ) => status === job.status ).length;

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
					counts={ job.counters ?? {} }
					quiet={ [ 'unchanged' ] }
				/>
			) : null }
			{ unfinished ? (
				<span className="flux-imports-progress">
					{ Number.isInteger( total ) && total > 0 ? (
						<progress
							max={ total }
							value={ Math.min( read, total ) }
							aria-label={ __( 'Records read', 'flux-importer' ) }
						/>
					) : null }
					<span className="description">
						{ Number.isInteger( total )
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
							  ) }
					</span>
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
			className="flux-imports-dialog"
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
 * from this page, and Cancel; a paused or failed one offers Resume.
 *
 * @param {Object}   props
 * @param {Object[]} props.items    The imports.
 * @param {number[]} props.driving  The imports this page is running.
 * @param {?number}  props.working  The import an action is under way on.
 * @param {Function} props.onRun    Runs an import from the page.
 * @param {Function} props.onResume Resumes a paused or failed import.
 * @param {Function} props.onCancel Asks to cancel an import.
 * @return {JSX.Element} The table.
 */
function JobsTable( { items, driving, working, onRun, onResume, onCancel } ) {
	const col = {
		name: __( 'Import', 'flux-importer' ),
		started: __( 'Started', 'flux-importer' ),
		status: __( 'Status', 'flux-importer' ),
		records: __( 'Records', 'flux-importer' ),
		actions: __( 'Actions', 'flux-importer' ),
	};
	return (
		<table className="wp-list-table widefat striped flux-imports-jobs">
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
					const name = jobName( job );
					const running = driving.includes( job.id );
					const busy = running || working === job.id;
					const unfinished = UNFINISHED.includes( job.status );
					const resumable =
						'paused' === job.status || 'failed' === job.status;
					return (
						<tr key={ job.id } className="is-expanded">
							<td
								className="column-primary"
								data-colname={ col.name }
							>
								<strong>{ name }</strong>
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
									className={ `flux-imports-badge is-${ job.status }` }
								>
									{ statusLabel( job.status ) }
								</span>
								{ job.error?.message ? (
									<span className="description flux-imports-note is-error">
										{ job.error.message }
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
								{ unfinished && ! resumable ? (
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
								{ unfinished || 'failed' === job.status ? (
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
	const [ extra, setExtra ] = useState( [] );
	const [ loadingMore, setLoadingMore ] = useState( false );
	const [ working, setWorking ] = useState( null );
	const [ status, setStatus ] = useState( null );
	const [ failure, setFailure ] = useState( null );
	const [ cancelling, setCancelling ] = useState( null );
	const [ cancelError, setCancelError ] = useState( null );
	const [ plan, setPlan ] = useState( null );
	const refreshJobs = list.refresh ?? list.retry;
	const refreshDryRuns = dryRuns.refresh;
	const refresh = useCallback( () => {
		refreshJobs();
		refreshDryRuns();
	}, [ refreshJobs, refreshDryRuns ] );
	const { latest, driving, drive } = useDriver( refresh );

	// What the page drove last is newer than the list until the list is read again.
	const merge = ( job ) =>
		latest[ job.id ] &&
		( latest[ job.id ].updatedAt ?? '' ) >= ( job.updatedAt ?? '' )
			? { ...job, ...latest[ job.id ] }
			: job;
	const firstIds = new Set( list.items.map( ( j ) => j.id ) );
	const items = [
		...list.items,
		...extra.filter( ( j ) => ! firstIds.has( j.id ) ),
	].map( merge );
	const hasMore = items.length < list.total;

	// Another request (a schedule, WP-CLI) may be running an import: read the list again while
	// one this page doesn't run has not ended.
	const others = items.some(
		( j ) =>
			( 'running' === j.status || 'created' === j.status ) &&
			! driving.includes( j.id )
	);
	useEffect( () => {
		if ( ! others ) {
			return undefined;
		}
		const timer = setInterval( refreshJobs, POLL_MS );
		return () => clearInterval( timer );
	}, [ others, refreshJobs ] );

	const run = async ( job, before = null ) => {
		setStatus( null );
		setFailure( null );
		setWorking( job.id );
		try {
			if ( before ) {
				await before();
			}
			setWorking( null );
			const ended = await drive( job.id );
			if ( ended ) {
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
		} finally {
			setWorking( null );
		}
	};

	const loadMore = async () => {
		const last = items[ items.length - 1 ];
		if ( ! last ) {
			return;
		}
		setLoadingMore( true );
		setFailure( null );
		try {
			const page = await moreJobs( last.id );
			setExtra( ( prev ) => [ ...prev, ...( page.items ?? [] ) ] );
		} catch ( e ) {
			setFailure(
				e?.message || __( 'Something went wrong.', 'flux-importer' )
			);
		} finally {
			setLoadingMore( false );
		}
	};

	const confirmCancel = async () => {
		const job = cancelling;
		setWorking( job.id );
		setCancelError( null );
		try {
			await changeJob( job.id, 'cancel' );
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
			setWorking( null );
			refresh();
		}
	};

	const running = count( items, 'running' );
	const failed = count( items, 'failed' );

	return (
		<>
			{ status ? (
				<p role="status" className="flux-imports-toolbar__status">
					{ status }
				</p>
			) : null }
			{ failure ? (
				<div
					className="notice notice-error inline flux-imports-notice"
					role="alert"
				>
					<p>{ failure }</p>
				</div>
			) : null }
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
										_n(
											'%s running',
											'%s running',
											running,
											'flux-importer'
										),
										formatNumber( running )
								  )
								: '',
							failed > 0
								? sprintf(
										/* translators: %s: a number of imports. */
										_n(
											'%s failed',
											'%s failed',
											failed,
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
