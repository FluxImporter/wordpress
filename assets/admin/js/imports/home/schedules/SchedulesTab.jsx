import { Button, DropdownMenu, FormToggle, Modal } from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { CheckIcon, CircleIcon, ClockIcon } from '../../ui/icons.jsx';
import { EmptyState } from '../../ui/states.jsx';
import { When } from '../../ui/When.jsx';
import { TabContent, TabSummary } from '../TabContent.jsx';
import { deleteSchedule, runSchedule, updateSchedule } from './api.js';
import { describeTiming, fromCron, launchMessage } from './cron.js';
import { RunLog } from './RunLog.jsx';
import { ScheduleDialog } from './ScheduleDialog.jsx';

/** `schedules/create` refuses more (`Scheduler::MAX_SCHEDULES`). */
const MAX_SCHEDULES = 20;

/**
 * A row action's refusal in words (EmDash `SchedulesTab.tsx`, "a row action's refusal in words"),
 * else the server's message.
 *
 * @param {Object} s The schedule.
 * @param {Object} e apiFetch's error.
 * @return {string} The sentence.
 */
function refusal( s, e ) {
	switch ( e?.code ) {
		case 'schedule_changed':
			return sprintf(
				/* translators: %s: the schedule's name. */
				__(
					'%s changed elsewhere. The list was read again; try again.',
					'flux-importer'
				),
				s.name
			);
		case 'schedule_busy':
			return sprintf(
				/* translators: %s: the schedule's name. */
				__(
					'%s is running a launch; try again when it ends.',
					'flux-importer'
				),
				s.name
			);
		case 'schedule_disabled':
			return sprintf(
				/* translators: %s: the schedule's name. */
				__( '%s is paused; switch it on first.', 'flux-importer' ),
				s.name
			);
		case 'missing_required':
			return sprintf(
				/* translators: %s: the schedule's name. */
				__(
					'%s: its template removes entries missing from the feed, so the schedule must say what to do about them. Choose a setting under "Entries missing from the feed" and save.',
					'flux-importer'
				),
				s.name
			);
		case 'schedule_not_found':
			return sprintf(
				/* translators: %s: the schedule's name. */
				__( '%s was deleted elsewhere.', 'flux-importer' ),
				s.name
			);
		default:
			return sprintf(
				/* translators: 1: the schedule's name, 2: why the action failed. */
				__( '%1$s: %2$s', 'flux-importer' ),
				s.name,
				e?.message || __( 'Something went wrong.', 'flux-importer' )
			);
	}
}

/**
 * The template's version note (EmDash `SchedulesTab.tsx`): an active schedule on an older
 * version than the saved one pauses at its next run, so it offers the current one; a paused one
 * takes the current one when switched on.
 *
 * @param {Object}      props
 * @param {Object}      props.s        The schedule.
 * @param {Object|null} props.template The schedule's template as listed, or null when deleted.
 * @param {Function}    props.onRepin  Moves the schedule to the template's current version.
 * @return {JSX.Element|null} The note.
 */
function TemplateNote( { s, template, onRepin } ) {
	if ( null === template ) {
		return s.enabled ? null : (
			<span className="description flux-imports-note">
				{ __(
					'Its template is no longer saved. Edit the schedule to choose one.',
					'flux-importer'
				) }
			</span>
		);
	}
	if ( template.revision === s.templateRevision ) {
		return null;
	}
	if ( ! s.enabled ) {
		return (
			<span className="description flux-imports-note">
				{ __(
					"Switched on, it runs the template's current version.",
					'flux-importer'
				) }
			</span>
		);
	}
	return (
		<span className="description flux-imports-note is-warning">
			{ __(
				'Will pause at its next run: its template changed.',
				'flux-importer'
			) }{ ' ' }
			<Button
				variant="link"
				aria-label={ sprintf(
					/* translators: %s: the schedule's name. */
					__( 'Use the current version for %s', 'flux-importer' ),
					s.name
				) }
				onClick={ () => onRepin( s, template ) }
			>
				{ __( 'Use the current version', 'flux-importer' ) }
			</Button>
		</span>
	);
}

function Check( { done, children } ) {
	return (
		<li className={ done ? 'is-done' : undefined }>
			{ done ? <CheckIcon /> : <CircleIcon /> }
			{ children }
		</li>
	);
}

/**
 * What a schedule still needs: a saved template and a saved URL source. Each line shows
 * once its list is read.
 *
 * @param {Object} props
 * @param {Object} props.templates The templates, from `useList`.
 * @param {Object} props.sources   The URL sources, from `useList`.
 * @return {JSX.Element} The checklist.
 */
function Missing( { templates, sources } ) {
	const t = templates.total;
	const s = sources.total;
	return (
		<ul className="flux-imports-checklist">
			{ 'ready' === templates.status ? (
				<Check done={ t > 0 }>
					{ t > 0
						? sprintf(
								/* translators: %s: a number of templates. */
								_n(
									'%s template saved',
									'%s templates saved',
									t,
									'flux-importer'
								),
								formatNumber( t )
						  )
						: __( 'No template saved yet', 'flux-importer' ) }
				</Check>
			) : null }
			{ 'ready' === sources.status ? (
				<Check done={ s > 0 }>
					{ s > 0
						? sprintf(
								/* translators: %s: a number of URL sources. */
								_n(
									'%s URL source saved',
									'%s URL sources saved',
									s,
									'flux-importer'
								),
								formatNumber( s )
						  )
						: __( 'No URL source yet', 'flux-importer' ) }
				</Check>
			) : null }
		</ul>
	);
}

/**
 * An address's host, for the Source column; the address itself when it does not parse.
 *
 * @param {string} url The address.
 * @return {string} The host.
 */
function hostOf( url ) {
	try {
		return new URL( url ).host;
	} catch {
		return url;
	}
}

/**
 * The When cell: the timing in words, then the next run, "Queued" or why it is paused.
 *
 * @param {Object} props
 * @param {Object} props.s The schedule.
 * @return {JSX.Element} The cell's content.
 */
function WhenCell( { s } ) {
	let state;
	if ( ! s.enabled ) {
		state = (
			<>
				<span className="flux-imports-badge is-paused">
					{ __( 'Paused', 'flux-importer' ) }
				</span>
				{ s.pause ? (
					<span className="description">
						{ ' ' }
						{ sprintf(
							/* translators: %s: why the schedule paused, such as "its source was deleted". */
							__( 'Because %s.', 'flux-importer' ),
							s.pause.message
						) }
					</span>
				) : null }
			</>
		);
	} else if ( s.due ) {
		state = (
			<span className="flux-imports-badge">
				{ __( 'Queued', 'flux-importer' ) }
			</span>
		);
	} else if ( s.nextRunAt ) {
		state = (
			<span className="description">
				{ __( 'Next:', 'flux-importer' ) } <When iso={ s.nextRunAt } />
			</span>
		);
	} else {
		state = (
			<span className="description">
				{ __( 'Not scheduled', 'flux-importer' ) }
			</span>
		);
	}
	return (
		<>
			{ describeTiming( fromCron( s.cron ) ) }
			<br />
			{ state }
		</>
	);
}

/**
 * Delete {name}? Asked before the schedule goes.
 *
 * @param {Object}   props
 * @param {Object}   props.s         The schedule.
 * @param {boolean}  props.busy      Whether the delete is under way.
 * @param {?string}  props.error     Why the last try failed, if it did.
 * @param {Function} props.onCancel  Keeps it.
 * @param {Function} props.onConfirm Deletes it.
 * @return {JSX.Element} The dialog.
 */
function ConfirmDelete( { s, busy, error, onCancel, onConfirm } ) {
	return (
		<Modal
			title={ sprintf(
				/* translators: %s: the schedule's name. */
				__( 'Delete %s?', 'flux-importer' ),
				s.name
			) }
			onRequestClose={ busy ? () => {} : onCancel }
			className="flux-admin flux-imports-dialog"
		>
			<div className="flux-imports-dialog__form">
				<p>
					{ sprintf(
						/* translators: %s: the schedule's name. */
						__(
							'%s stops running. The imports it ran stay.',
							'flux-importer'
						),
						s.name
					) }
				</p>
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
						onClick={ onCancel }
					>
						{ __( 'Cancel', 'flux-importer' ) }
					</Button>
					<Button
						variant="primary"
						isDestructive
						isBusy={ busy }
						onClick={ onConfirm }
					>
						{ __( 'Delete schedule', 'flux-importer' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}

/**
 * The schedules' table (Schedules.dc.html): Schedule, Source, When (UTC), Last run, Active and
 * the row's actions. Narrow, wp-list-table stacks each row with its column names.
 *
 * @param {Object}   props
 * @param {Object[]} props.items     The schedules.
 * @param {Object}   props.templates The templates, from `useList`.
 * @param {Object}   props.sources   The URL sources, from `useList`.
 * @param {string}   props.working   The id of the row an action is running on, if any.
 * @param {Function} props.onToggle  Pauses or resumes a schedule.
 * @param {Function} props.onRun     Runs a schedule now.
 * @param {Function} props.onEdit    Opens a schedule in the dialog.
 * @param {Function} props.onLog     Opens a schedule's run log.
 * @param {Function} props.onDelete  Asks to delete a schedule.
 * @param {Function} props.onRepin   Moves a schedule to its template's current version.
 * @return {JSX.Element} The table.
 */
function SchedulesTable( {
	items,
	templates,
	sources,
	working,
	onToggle,
	onRun,
	onEdit,
	onLog,
	onDelete,
	onRepin,
} ) {
	const templateName = ( id ) =>
		templates.items.find( ( t ) => t.id === id )?.name ??
		__( 'Deleted template', 'flux-importer' );
	const col = {
		schedule: __( 'Schedule', 'flux-importer' ),
		source: __( 'Source', 'flux-importer' ),
		when: __( 'When', 'flux-importer' ),
		last: __( 'Last run', 'flux-importer' ),
		active: __( 'Active', 'flux-importer' ),
		actions: __( 'Actions', 'flux-importer' ),
	};
	return (
		<table className="wp-list-table widefat striped flux-imports-schedules">
			<thead>
				<tr>
					<th scope="col" className="column-primary">
						{ col.schedule }
					</th>
					<th scope="col">{ col.source }</th>
					<th scope="col">{ col.when }</th>
					<th scope="col">{ col.last }</th>
					<th scope="col">{ col.active }</th>
					<th scope="col">
						<span className="screen-reader-text">
							{ col.actions }
						</span>
					</th>
				</tr>
			</thead>
			<tbody>
				{ items.map( ( s ) => {
					const source = sources.items.find(
						( r ) => r.id === s.sourceId
					);
					const busy = working === s.id;
					const template =
						templates.items.find(
							( t ) => t.id === s.templateId
						) ?? null;
					return (
						<tr key={ s.id } className="is-expanded">
							<td className="column-primary">
								<strong>{ s.name }</strong>
								<br />
								<span className="description">
									{ templateName( s.templateId ) }
								</span>
								<TemplateNote
									s={ s }
									template={ template }
									onRepin={ onRepin }
								/>
							</td>
							<td data-colname={ col.source }>
								{ source ? (
									<>
										{ source.name }
										<br />
										<code>{ hostOf( source.url ) }</code>
									</>
								) : (
									__( 'Deleted source', 'flux-importer' )
								) }
							</td>
							<td data-colname={ col.when }>
								<WhenCell s={ s } />
							</td>
							<td data-colname={ col.last }>
								{ s.lastLaunch ? (
									<>
										<When iso={ s.lastLaunch.at } />
										<br />
										<span
											className={
												'failed' ===
												s.lastLaunch.outcome
													? 'description is-error'
													: 'description'
											}
										>
											{ launchMessage( s.lastLaunch ) }
										</span>
									</>
								) : (
									<span className="description">
										{ __(
											'Never launched',
											'flux-importer'
										) }
									</span>
								) }
							</td>
							<td data-colname={ col.active }>
								<FormToggle
									checked={ s.enabled }
									aria-disabled={ busy || undefined }
									aria-label={ sprintf(
										/* translators: %s: the schedule's name. */
										__( 'Active: %s', 'flux-importer' ),
										s.name
									) }
									onChange={ () => ! busy && onToggle( s ) }
								/>
							</td>
							<td
								data-colname={ col.actions }
								className="flux-imports-schedules__actions"
							>
								<Button
									variant="tertiary"
									disabled={ ! s.enabled }
									aria-disabled={ busy || undefined }
									aria-label={ sprintf(
										/* translators: %s: the schedule's name. */
										__( 'Run now %s', 'flux-importer' ),
										s.name
									) }
									onClick={ () => ! busy && onRun( s ) }
								>
									{ __( 'Run now', 'flux-importer' ) }
								</Button>
								<DropdownMenu
									popoverProps={ { className: 'flux-admin' } }
									toggleProps={ {
										'data-schedule-actions': s.id,
									} }
									icon="ellipsis"
									label={ sprintf(
										/* translators: %s: the schedule's name. */
										__( 'Actions for %s', 'flux-importer' ),
										s.name
									) }
									controls={ [
										{
											title: __(
												'Edit',
												'flux-importer'
											),
											onClick: () => onEdit( s ),
										},
										{
											title: __(
												'Run log',
												'flux-importer'
											),
											onClick: () => onLog( s ),
										},
										{
											title: __(
												'Delete',
												'flux-importer'
											),
											onClick: () => onDelete( s ),
										},
									] }
								/>
							</td>
						</tr>
					);
				} ) }
			</tbody>
		</table>
	);
}

/**
 * Where focus goes when a dialog opened for `s` closes: its row's menu, or New schedule.
 *
 * @param {Object|null|undefined} s The schedule the dialog was for; null for a new one.
 * @return {string} A selector.
 */
const returnTo = ( s ) =>
	s ? `[data-schedule-actions="${ s.id }"]` : '[data-schedule-new]';

/**
 * The Schedules tab (Schedules.dc.html; EmDash `home/schedules/SchedulesTab.tsx`): New
 * schedule, the summary line, and each schedule with its template, source, timing and next
 * run (UTC), last launch, an Active switch (pause and resume), Run now, Edit, Run log and Delete.
 *
 * @param {Object}   props
 * @param {Object}   props.list      The schedules, from `useList`.
 * @param {Object}   props.templates The templates, from `useList`.
 * @param {Object}   props.sources   The URL sources, from `useList`.
 * @param {Function} props.goTo      Opens a tab.
 * @return {JSX.Element} The tab.
 */
export function SchedulesTab( { list, templates, sources, goTo = () => {} } ) {
	// `undefined`: closed; null: a new schedule; a row: that schedule.
	const [ editing, setEditing ] = useState( undefined );
	// Whether the Edit dialog opened to ask for the missing setting (`missing_required`).
	const [ asking, setAsking ] = useState( false );
	const [ deleting, setDeleting ] = useState( null );
	const [ logging, setLogging ] = useState( null );
	const [ working, setWorking ] = useState( null );
	const [ status, setStatus ] = useState( null );
	const [ failure, setFailure ] = useState( null );
	const [ deleteError, setDeleteError ] = useState( null );
	// A control to focus once the list shows the change: a row's menu after Edit, New schedule after Delete.
	const [ focusAfter, setFocusAfter ] = useState( null );
	const refresh = list.refresh ?? list.retry;

	useEffect( () => {
		if ( null === focusAfter ) {
			return;
		}
		const target = document.querySelector( focusAfter );
		if ( target ) {
			target.focus();
			setFocusAfter( null );
		}
	}, [ focusAfter, list.items ] );
	const n = list.total;
	const paused = list.items.filter( ( s ) => ! s.enabled ).length;
	const atLimit = n >= MAX_SCHEDULES;
	// Shown once the list has loaded, and kept while it reads again after a change.
	const toolbar =
		'ready' === list.status || ( 'loading' === list.status && status );

	// The list reads again without its loading state, so the table and the focused control stay;
	// after a failure too, so a stale revision is not sent twice. Resolves with the refusal, or null.
	const act = async ( s, run, done, { banner = true } = {} ) => {
		setWorking( s.id );
		setStatus( null );
		setFailure( null );
		try {
			await run();
			setStatus( done );
			return null;
		} catch ( e ) {
			const why = refusal( s, e );
			if ( 'missing_required' === e?.code ) {
				// Switched on or moved to the current version, it needs a missing setting:
				// Edit opens on it (the dialog says why), as the server can't run it without.
				setEditing( s );
				setAsking( true );
				// The template took up `rules.missing` since the list was read, perhaps in
				// another tab: read the templates again, so the dialog shows the setting.
				( templates.refresh ?? templates.retry )?.();
				return why;
			}
			if ( banner ) {
				setFailure( why );
			}
			return why;
		} finally {
			setWorking( null );
			refresh();
		}
	};

	const onToggle = ( s ) =>
		act(
			s,
			() =>
				updateSchedule( s.id, {
					revision: s.revision,
					enabled: ! s.enabled,
				} ),
			s.enabled
				? sprintf(
						/* translators: %s: the schedule's name. */
						__( 'Paused %s.', 'flux-importer' ),
						s.name
				  )
				: sprintf(
						/* translators: %s: the schedule's name. */
						__( 'Resumed %s.', 'flux-importer' ),
						s.name
				  )
		);
	const onRepin = ( s, template ) =>
		act(
			s,
			() =>
				updateSchedule( s.id, {
					revision: s.revision,
					templateId: s.templateId,
					templateRevision: template.revision,
				} ),
			sprintf(
				/* translators: %s: the schedule's name. */
				__(
					"Updated %s to its template's current version.",
					'flux-importer'
				),
				s.name
			)
		);
	const onRun = ( s ) =>
		act(
			s,
			() => runSchedule( s.id ),
			sprintf(
				/* translators: %s: the schedule's name. */
				__( 'Queued a run of %s.', 'flux-importer' ),
				s.name
			)
		);

	return (
		<>
			{ toolbar ? (
				<div className="flux-imports-toolbar">
					<Button
						variant="secondary"
						data-schedule-new
						disabled={ atLimit }
						aria-describedby={
							atLimit ? 'flux-imports-schedule-limit' : undefined
						}
						onClick={ () => {
							setStatus( null );
							setFailure( null );
							setAsking( false );
							setEditing( null );
						} }
					>
						{ __( 'New schedule', 'flux-importer' ) }
					</Button>
					{ atLimit ? (
						<p
							id="flux-imports-schedule-limit"
							className="description"
						>
							{ sprintf(
								/* translators: %d: the most schedules a site holds. */
								__(
									'The site holds at most %d schedules. Delete one to add another.',
									'flux-importer'
								),
								MAX_SCHEDULES
							) }
						</p>
					) : null }
					{ status ? (
						<p
							role="status"
							className="flux-imports-toolbar__status"
						>
							{ status }
						</p>
					) : null }
				</div>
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
				loadingLabel={ __( 'Loading schedules', 'flux-importer' ) }
				failedTitle={ __(
					'Schedules could not be loaded.',
					'flux-importer'
				) }
				empty={
					<EmptyState
						icon={ <ClockIcon /> }
						title={ __( 'No schedules yet', 'flux-importer' ) }
						text={ __(
							'A schedule runs a saved template on a saved URL source, on a timer.',
							'flux-importer'
						) }
					>
						<Missing templates={ templates } sources={ sources } />
					</EmptyState>
				}
				summary={
					<TabSummary
						lead={ sprintf(
							/* translators: %s: a number of schedules. */
							_n(
								'%s schedule',
								'%s schedules',
								n,
								'flux-importer'
							),
							formatNumber( n )
						) }
						rest={ [
							paused > 0
								? sprintf(
										/* translators: %s: a number of schedules. */
										_n(
											'%s paused',
											'%s paused',
											paused,
											'flux-importer'
										),
										formatNumber( paused )
								  )
								: '',
							__( 'times in UTC', 'flux-importer' ),
						] }
					/>
				}
			>
				<SchedulesTable
					items={ list.items }
					templates={ templates }
					sources={ sources }
					working={ working }
					onToggle={ onToggle }
					onRun={ onRun }
					onEdit={ ( s ) => {
						setStatus( null );
						setFailure( null );
						setAsking( false );
						setEditing( s );
					} }
					onLog={ ( s ) => setLogging( s ) }
					onDelete={ ( s ) => {
						setDeleteError( null );
						setDeleting( s );
					} }
					onRepin={ onRepin }
				/>
			</TabContent>
			{ undefined === editing ? null : (
				<ScheduleDialog
					schedule={ editing }
					templates={ templates }
					sources={ sources }
					goTo={ goTo }
					required={ asking }
					// The token applies at once: the list reads again, so a reopened dialog shows it.
					onTriggerChange={ refresh }
					onClose={ () => {
						setFocusAfter( returnTo( editing ) );
						setEditing( undefined );
					} }
					onSaved={ ( schedule, created ) => {
						setFocusAfter( returnTo( editing ) );
						setEditing( undefined );
						setStatus(
							created
								? sprintf(
										/* translators: %s: the schedule's name. */
										__( 'Created %s.', 'flux-importer' ),
										schedule.name
								  )
								: sprintf(
										/* translators: %s: the schedule's name. */
										__( 'Saved %s.', 'flux-importer' ),
										schedule.name
								  )
						);
						refresh();
					} }
				/>
			) }
			{ logging ? (
				<RunLog
					schedule={ logging }
					onClose={ () => {
						setFocusAfter( returnTo( logging ) );
						setLogging( null );
					} }
				/>
			) : null }
			{ deleting ? (
				<ConfirmDelete
					s={ deleting }
					busy={ working === deleting.id }
					error={ deleteError }
					onCancel={ () => {
						setFocusAfter( returnTo( deleting ) );
						setDeleting( null );
					} }
					onConfirm={ async () => {
						// The row as the list last read it: after a refusal it has the new revision.
						const s =
							list.items.find( ( r ) => r.id === deleting.id ) ??
							deleting;
						let code = null;
						const why = await act(
							s,
							() =>
								deleteSchedule( s.id, s.revision ).catch(
									( e ) => {
										code = e?.code ?? null;
										throw e;
									}
								),
							sprintf(
								/* translators: %s: the schedule's name. */
								__( 'Deleted %s.', 'flux-importer' ),
								s.name
							),
							{ banner: false }
						);
						if ( 'schedule_not_found' === code ) {
							// Nothing is left to delete: close, and say so above the list.
							setDeleteError( null );
							setFailure( why );
							setDeleting( null );
							setFocusAfter( '[data-schedule-new]' );
							return;
						}
						// A refused delete keeps the dialog, with why, where the user is looking.
						setDeleteError( why );
						if ( null === why ) {
							setDeleting( null );
							setFocusAfter( '[data-schedule-new]' );
						}
					} }
				/>
			) : null }
		</>
	);
}
