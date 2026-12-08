import { Button, Modal, Notice, Spinner } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { adminLocale, formatNumber } from '../../ui/format.js';
import { RecordCounts } from '../../ui/RecordCounts.jsx';
import { When, whenLabel } from '../../ui/When.jsx';
import { jobUrl } from '../links.js';
import { getScheduleRuns } from './api.js';
import { describeTiming, fromCron } from './cron.js';

/**
 * A run's outcome in words (EmDash `RUN_OUTCOMES`); one a newer version added reads as unknown.
 *
 * @param {string} outcome The run's outcome.
 * @return {string} The words.
 */
function outcomeLabel( outcome ) {
	const words = {
		completed: __( 'Completed', 'flux-importer' ),
		failed: __( 'Failed', 'flux-importer' ),
		cancelled: __( 'Cancelled', 'flux-importer' ),
		missing_refused: __(
			'Stopped: too many entries were missing from the feed',
			'flux-importer'
		),
		empty_feed: __( 'Stopped: the feed was empty', 'flux-importer' ),
		too_few_records: __(
			'Stopped: the source had too few records',
			'flux-importer'
		),
	};
	return Object.hasOwn( words, outcome )
		? words[ outcome ]
		: __( 'Unknown outcome', 'flux-importer' );
}

/**
 * An email's kind in words (EmDash `ALERT_KINDS`); one a newer version added reads as unknown.
 *
 * @param {string} kind The notification's kind.
 * @return {string} The words.
 */
function alertLabel( kind ) {
	const words = {
		summary: __( 'Run summary', 'flux-importer' ),
		fetch_failed: __( "The feed couldn't be fetched", 'flux-importer' ),
		source_syntax: __( "The source couldn't be read", 'flux-importer' ),
		too_few_records: __(
			'The source had too few records',
			'flux-importer'
		),
		schedule_paused: __( 'The schedule paused itself', 'flux-importer' ),
	};
	return Object.hasOwn( words, kind )
		? words[ kind ]
		: __( 'Unknown outcome', 'flux-importer' );
}

/**
 * The badge class for an outcome: completed, failed, or stopped by a check (paused colours).
 *
 * @param {string} outcome The run's outcome.
 * @return {string} The class names.
 */
function outcomeClass( outcome ) {
	if ( 'completed' === outcome ) {
		return 'flux-imports-badge is-completed';
	}
	if ( 'failed' === outcome ) {
		return 'flux-imports-badge is-failed';
	}
	return [ 'missing_refused', 'empty_feed', 'too_few_records' ].includes(
		outcome
	)
		? 'flux-imports-badge is-paused'
		: 'flux-imports-badge';
}

/**
 * Who was emailed, and who could not be (EmDash `Told`): the addresses comma-joined.
 *
 * @param {Object}   props
 * @param {Object[]} props.told `{to, ok}` per recipient.
 * @return {JSX.Element} The lines.
 */
function Told( { told } ) {
	const sent = told.filter( ( n ) => n.ok ).map( ( n ) => n.to );
	const failed = told.filter( ( n ) => ! n.ok ).map( ( n ) => n.to );
	return (
		<>
			{ 0 === sent.length ? null : (
				<p className="flux-imports-runlog__told description">
					{ sprintf(
						/* translators: %s: email addresses, separated by commas. */
						__( 'Emailed %s', 'flux-importer' ),
						sent.join( ', ' )
					) }
				</p>
			) }
			{ 0 === failed.length ? null : (
				<p className="flux-imports-runlog__told is-error">
					{ sprintf(
						/* translators: %s: email addresses, separated by commas. */
						__( "Couldn't email %s", 'flux-importer' ),
						failed.join( ', ' )
					) }
				</p>
			) }
		</>
	);
}

/**
 * The schedule's emails about launches that made no job (EmDash `LaunchAlerts`): one line per
 * alert, its recipients together, newest first.
 *
 * @param {Object}   props
 * @param {Object[]} props.alerts The records, newest first.
 * @return {JSX.Element} The section.
 */
function LaunchAlerts( { alerts } ) {
	const grouped = [];
	for ( const n of alerts ) {
		const last = grouped[ grouped.length - 1 ];
		if ( last && last.at === n.at && last.kind === n.kind ) {
			last.told.push( n );
		} else {
			grouped.push( { at: n.at, kind: n.kind, told: [ n ] } );
		}
	}
	const heading = 'flux-imports-runlog-alerts';
	return (
		<div className="flux-imports-runlog__alerts">
			<h3 id={ heading }>
				{ __( "Alerts about runs that didn't start", 'flux-importer' ) }
			</h3>
			<ul aria-labelledby={ heading }>
				{ grouped.map( ( a ) => (
					<li key={ `${ a.at } ${ a.kind }` }>
						<p>
							<When iso={ a.at } />
							{ ' · ' }
							{ alertLabel( a.kind ) }
						</p>
						<Told told={ a.told } />
					</li>
				) ) }
			</ul>
		</div>
	);
}

/**
 * The runs' table: when each finished (UTC), its outcome with who was emailed, its counts, and
 * its row on the Jobs tab.
 *
 * @param {Object}   props
 * @param {Object[]} props.runs The runs, newest first.
 * @return {JSX.Element} The table.
 */
function RunsTable( { runs } ) {
	const locale = adminLocale();
	const col = {
		finished: __( 'Finished', 'flux-importer' ),
		outcome: __( 'Outcome', 'flux-importer' ),
		counts: __( 'Records', 'flux-importer' ),
		open: __( 'Import', 'flux-importer' ),
	};
	return (
		<table className="wp-list-table widefat striped flux-imports-runlog">
			<thead>
				<tr>
					<th scope="col" className="column-primary">
						{ col.finished }
					</th>
					<th scope="col">{ col.outcome }</th>
					<th scope="col">{ col.counts }</th>
					<th scope="col">
						<span className="screen-reader-text">{ col.open }</span>
					</th>
				</tr>
			</thead>
			<tbody>
				{ runs.map( ( run ) => (
					<tr key={ run.jobId } className="is-expanded">
						<td className="column-primary">
							<When iso={ run.at } />
						</td>
						<td data-colname={ col.outcome }>
							<span className={ outcomeClass( run.outcome ) }>
								{ outcomeLabel( run.outcome ) }
							</span>
							{ run.rolledBack ? (
								<>
									{ ' ' }
									<span className="flux-imports-badge">
										{ __( 'Rolled back', 'flux-importer' ) }
									</span>
								</>
							) : null }
							{ run.notified ? (
								<Told told={ run.notified } />
							) : null }
						</td>
						<td data-colname={ col.counts }>
							<RecordCounts
								counts={ run.counters }
								quiet={ [ 'unchanged' ] }
							/>
						</td>
						<td data-colname={ col.open }>
							<a
								href={ jobUrl( run.jobId ) }
								aria-label={ sprintf(
									/* translators: %s: when the import finished, such as "Today 06:00 UTC". */
									__(
										'Open the import that finished %s',
										'flux-importer'
									),
									whenLabel( run.at, Date.now(), locale )
								) }
							>
								{ __( 'Open', 'flux-importer' ) }
							</a>
						</td>
					</tr>
				) ) }
			</tbody>
		</table>
	);
}

/**
 * A schedule's run log (EmDash `home/schedules/RunLog.tsx`): its last runs (at most 10, the
 * route's `RUNS_SHOWN`), newest first, with who each run's email went to, and its alerts about
 * launches that made no job. Its sentence says when the schedule runs and, once runs are read,
 * how many it shows (EmDash `runLogSentence`).
 *
 * @param {Object}   props
 * @param {Object}   props.schedule The schedule.
 * @param {Function} props.onClose  Closes the dialog.
 * @return {JSX.Element} The dialog.
 */
export function RunLog( { schedule, onClose } ) {
	const [ state, setState ] = useState( { status: 'loading' } );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		let live = true;
		setState( { status: 'loading' } );
		getScheduleRuns( schedule.id ).then(
			( data ) =>
				live &&
				setState( {
					status: 'ready',
					runs: data?.runs ?? [],
					alerts: data?.alerts ?? [],
				} ),
			( error ) => live && setState( { status: 'failed', error } )
		);
		return () => {
			live = false;
		};
	}, [ schedule.id, attempt ] );

	let body;
	if ( 'loading' === state.status ) {
		body = (
			<p className="flux-imports-notice is-waiting">
				<Spinner />
				{ __( 'Loading the run log', 'flux-importer' ) }
			</p>
		);
	} else if ( 'failed' === state.status ) {
		body = (
			<Notice status="error" isDismissible={ false }>
				{ state.error?.message ||
					__(
						'The run log could not be loaded.',
						'flux-importer'
					) }{ ' ' }
				<Button
					variant="secondary"
					onClick={ () => setAttempt( ( n ) => n + 1 ) }
				>
					{ __( 'Try again', 'flux-importer' ) }
				</Button>
			</Notice>
		);
	} else {
		body = (
			<>
				{ 0 === state.runs.length ? (
					<p>{ __( 'No runs yet.', 'flux-importer' ) }</p>
				) : (
					<RunsTable runs={ state.runs } />
				) }
				{ 0 === state.alerts.length ? null : (
					<LaunchAlerts alerts={ state.alerts } />
				) }
			</>
		);
	}

	const timing = describeTiming( fromCron( schedule.cron ) );
	const shown = 'ready' === state.status ? state.runs.length : 0;
	const sentence =
		0 === shown
			? timing
			: sprintf(
					/* translators: 1: when the schedule runs, such as "Daily at 06:00 UTC", 2: a number of runs. */
					_n(
						'%1$s · %2$s run',
						'%1$s · last %2$s runs, newest first',
						shown,
						'flux-importer'
					),
					timing,
					formatNumber( shown )
			  );

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: the schedule's name. */
				__( '%s: run log', 'flux-importer' ),
				schedule.name
			) }
			onRequestClose={ onClose }
			className="flux-admin flux-imports-dialog flux-imports-dialog--log"
		>
			<p className="flux-imports-dialog__sentence">{ sentence }</p>
			<div className="flux-imports-dialog__form">
				{ body }
				<div className="flux-imports-dialog__actions">
					<Button variant="secondary" onClick={ onClose }>
						{ __( 'Close', 'flux-importer' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}
