import { Button, Modal } from '@wordpress/components';
import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { changeJob, downloadLog } from '../../home/jobs/api.js';
import { stepToEnd } from '../../home/jobs/steps.js';
import { refusal } from '../../home/jobs/words.js';
import { formatNumber } from '../../ui/format.js';
import { RecordCounts } from '../../ui/RecordCounts.jsx';
import { StepHeader } from '../StepHeader.jsx';
import { useWizard } from '../context.js';
import { Problem } from '../source/tabs.jsx';

/** The job's name in a refusal. */
const NAME = () => __( 'The import', 'flux-importer' );

/**
 * Where the imported entries are listed in the admin.
 *
 * @param {Object} target The template's target.
 * @return {string} The URL.
 */
export function entriesUrl( target ) {
	if ( 'user' === target?.entity ) {
		return 'users.php';
	}
	if ( 'term' === target?.entity ) {
		return `edit-tags.php?taxonomy=${ encodeURIComponent(
			target.taxonomy
		) }`;
	}
	return `edit.php?post_type=${ encodeURIComponent(
		target?.postType ?? 'post'
	) }`;
}

/**
 * Cancel the import? Asked before it stops for good.
 *
 * @param {Object}   props
 * @param {boolean}  props.busy      Whether the cancel is under way.
 * @param {Function} props.onKeep    Keeps it.
 * @param {Function} props.onConfirm Cancels it.
 * @return {JSX.Element} The dialog.
 */
function ConfirmCancel( { busy, onKeep, onConfirm } ) {
	return (
		<Modal
			title={ __( 'Cancel the import?', 'flux-importer' ) }
			onRequestClose={ busy ? () => {} : onKeep }
			className="flux-admin flux-imports-dialog"
		>
			<div className="flux-imports-dialog__form">
				<p>
					{ __( 'Records already written stay.', 'flux-importer' ) }
				</p>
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
 * Run (spec §1, the brief): the real run, stepped from this page with its live counts, Pause and
 * Resume, and Cancel (asked first); then the result, with View the entries and New import. Its log
 * downloads as CSV throughout, and the failed records' log once records failed (parity slice 12).
 *
 * @return {JSX.Element} The step.
 */
export function RunStep() {
	const { state, dispatch, restart, heading } = useWizard();
	// After Cancel the import, its trigger is gone: focus goes to the step's heading.
	const [ refocus, setRefocus ] = useState( false );
	const job = state.run;
	const [ problem, setProblem ] = useState( null );
	const [ working, setWorking ] = useState( false );
	const [ confirming, setConfirming ] = useState( false );
	// One download at a time, as a Jobs row allows: a double click saves one file.
	const [ downloading, setDownloading ] = useState( false );
	const driving = useRef( false );
	const mounted = useRef( true );

	useEffect(
		() => () => {
			mounted.current = false;
			driving.current = false;
		},
		[]
	);

	const drive = useCallback(
		async ( id ) => {
			if ( driving.current ) {
				return;
			}
			driving.current = true;
			try {
				const { elsewhere } = await stepToEnd( id, {
					keepGoing: () => driving.current && mounted.current,
					onStep: ( step ) =>
						dispatch( { type: 'runStepped', job: step } ),
				} );
				if ( elsewhere && mounted.current ) {
					setProblem(
						__(
							'Another window or process is running this import. See all imports to follow it.',
							'flux-importer'
						)
					);
				}
			} catch ( e ) {
				if ( mounted.current ) {
					setProblem( refusal( NAME(), e ) );
				}
			} finally {
				driving.current = false;
			}
		},
		[ dispatch ]
	);

	const status = job?.status;
	useEffect( () => {
		if ( job && ( 'created' === status || 'running' === status ) ) {
			drive( job.id );
		}
		// Driven again when a resume makes it run.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ status, drive ] );

	const act = async ( action ) => {
		setWorking( true );
		setProblem( null );
		if ( 'resume' !== action ) {
			driving.current = false;
		}
		try {
			const next = await changeJob( job.id, action );
			dispatch( { type: 'runStepped', job: next } );
			if ( 'cancel' === action ) {
				setRefocus( true );
			}
		} catch ( e ) {
			setProblem( refusal( NAME(), e ) );
		} finally {
			setWorking( false );
			setConfirming( false );
		}
	};

	const download = async ( only ) => {
		if ( downloading ) {
			return;
		}
		setDownloading( true );
		setProblem( null );
		try {
			await downloadLog( job.id, only );
		} catch ( e ) {
			setProblem( refusal( NAME(), e ) );
		} finally {
			if ( mounted.current ) {
				setDownloading( false );
			}
		}
	};

	// Runs after the dialog closed and gave focus back to a button no longer there.
	useEffect( () => {
		if ( refocus && ! confirming ) {
			heading.current?.focus();
			setRefocus( false );
		}
	}, [ refocus, confirming, heading ] );

	if ( ! job ) {
		return null;
	}

	const read = job.read ?? 0;
	const total = job.recordTotal;
	const counts = { ...( job.counters ?? {} ) };
	const unchanged = counts.unchanged ?? 0;
	delete counts.unchanged;
	const ended = [ 'completed', 'cancelled', 'failed' ].includes( status );

	let lead;
	if ( 'completed' === status ) {
		lead = __( 'Import complete.', 'flux-importer' );
	} else if ( 'cancelled' === status ) {
		lead = __(
			'Import cancelled. Records already written stay.',
			'flux-importer'
		);
	} else if ( 'failed' === status ) {
		lead = __( 'The import failed.', 'flux-importer' );
	} else if ( 'paused' === status ) {
		lead = __(
			'Paused. Resume to go on from where it stopped.',
			'flux-importer'
		);
	} else {
		lead = __(
			'Importing. Keep this page open until it ends.',
			'flux-importer'
		);
	}

	const progress = Number.isInteger( total )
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

	return (
		<div className="flux-wizard-step">
			<StepHeader
				step="run"
				summary={ __(
					'The import writes the records the dry run checked.',
					'flux-importer'
				) }
			/>
			<div className="flux-wizard-run">
				<p className="flux-wizard-run__lead" role="status">
					{ lead }
				</p>
				{ ended ? null : (
					<>
						<label
							htmlFor="flux-wizard-progress"
							className="flux-wizard-run__progress-label"
						>
							{ progress }
						</label>
						<progress
							id="flux-wizard-progress"
							className="flux-wizard-run__progress"
							max={
								Number.isInteger( total ) && total > 0
									? total
									: undefined
							}
							value={
								Number.isInteger( total ) && total > 0
									? read
									: undefined
							}
						/>
					</>
				) }
				<RecordCounts counts={ counts } />
				{ unchanged > 0 ? (
					<p className="description">
						{ sprintf(
							/* translators: %s: a number of records. */
							_n(
								'%s record was already up to date.',
								'%s records were already up to date.',
								unchanged,
								'flux-importer'
							),
							formatNumber( unchanged )
						) }
					</p>
				) : null }
				{ ( job.warnings ?? [] ).length > 0 ? (
					// What the import was created with: a fetch's warnings (connectors.md D49), the
					// publish warning (§2.18.5).
					<div className="notice notice-warning inline flux-imports-notice">
						{ job.warnings.map( ( warning, i ) => (
							<p key={ i }>{ warning }</p>
						) ) }
					</div>
				) : null }
				{ job.error ? <Problem text={ job.error.message } /> : null }
				{ problem ? <Problem text={ problem } /> : null }
				<div className="flux-wizard-run__actions">
					{ 'created' === status || 'running' === status ? (
						<Button
							variant="secondary"
							disabled={ working }
							onClick={ () => act( 'pause' ) }
						>
							{ __( 'Pause', 'flux-importer' ) }
						</Button>
					) : null }
					{ 'paused' === status ? (
						<Button
							variant="primary"
							disabled={ working }
							onClick={ () => act( 'resume' ) }
						>
							{ __( 'Resume', 'flux-importer' ) }
						</Button>
					) : null }
					{ ended ? null : (
						<Button
							variant="tertiary"
							isDestructive
							disabled={ working }
							onClick={ () => setConfirming( true ) }
						>
							{ __( 'Cancel', 'flux-importer' ) }
						</Button>
					) }
					{ ended && 'failed' !== status ? (
						<a
							className="button button-primary"
							href={ entriesUrl( state.template.target ) }
						>
							{ __( 'View the entries', 'flux-importer' ) }
						</a>
					) : null }
					<Button
						variant="secondary"
						aria-disabled={ downloading || undefined }
						onClick={ () => download() }
					>
						{ __( 'Download log', 'flux-importer' ) }
					</Button>
					{ job.counters?.failed > 0 ? (
						<Button
							variant="secondary"
							aria-disabled={ downloading || undefined }
							onClick={ () => download( 'failed' ) }
						>
							{ __( 'Download failed records', 'flux-importer' ) }
						</Button>
					) : null }
					{ ended ? (
						<Button variant="secondary" onClick={ restart }>
							{ __( 'New import', 'flux-importer' ) }
						</Button>
					) : null }
				</div>
			</div>
			{ confirming ? (
				<ConfirmCancel
					busy={ working }
					onKeep={ () => setConfirming( false ) }
					onConfirm={ () => act( 'cancel' ) }
				/>
			) : null }
		</div>
	);
}
