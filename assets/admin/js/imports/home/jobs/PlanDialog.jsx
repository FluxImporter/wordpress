import { Button, Modal, Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { Plan, PlanLead, isChecking, planBlocked } from '../../ui/Plan.jsx';
import { startJob } from './api.js';
import { stepToEnd } from './steps.js';
import { jobName, refusal } from './words.js';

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
	const [ problem, setProblem ] = useState( null );
	const [ starting, setStarting ] = useState( false );
	const [ said, setSaid ] = useState( '' );
	const startingNow = useRef( false );
	const unfinished = isChecking( job );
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

	const reason = planBlocked( job );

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

	return (
		<Modal
			title={ sprintf(
				/* translators: %s: the template's name. */
				__( 'Dry run of %s', 'flux-importer' ),
				name
			) }
			onRequestClose={ starting ? () => {} : onClose }
			className="flux-admin flux-imports-dialog flux-imports-plan"
			size="large"
		>
			<div className="flux-imports-dialog__form">
				<p role="status" className="screen-reader-text">
					{ said }
				</p>
				<PlanLead job={ job } spinner={ <Spinner /> } />
				{ problem ? (
					<div
						role="alert"
						className="notice notice-error inline flux-imports-notice"
					>
						<p>{ problem }</p>
					</div>
				) : null }
				<Plan job={ job } name={ name } />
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
