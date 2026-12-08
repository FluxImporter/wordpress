import { Button, Spinner } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { changeJob, startJob } from '../../home/jobs/api.js';
import { launchError } from '../../home/schedules/cron.js';
import { stepToEnd } from '../../home/jobs/steps.js';
import { refusal } from '../../home/jobs/words.js';
import {
	isChecking,
	isFinal,
	isStopped,
	Plan,
	PlanLead,
	planBlocked,
} from '../../ui/Plan.jsx';
import { StepHeader } from '../StepHeader.jsx';
import { createDryRun, fetchSource } from '../api.js';
import { useWizard } from '../context.js';
import {
	draftOf,
	isEdited,
	minRecordsOf,
	pagedBlockOf,
	pagedFetchFor,
	pagingProblemsOf,
} from '../state.js';
import { Problem } from '../source/tabs.jsx';

/**
 * The dry run's body (spec §5): the data, `publish`, `minRecords` when one is set (EmDash Task 30;
 * the real run keeps the dry run's), and the saved template by id when the draft is
 * that template unchanged, otherwise the draft itself. A one-off run finds nothing missing, so the
 * draft goes without `rules.missing`.
 *
 * @param {Object} state The wizard's state.
 * @return {Object} The body of `POST jobs`.
 */
export function jobBody( state ) {
	const { source, base, delimiter } = state;
	const minRecords = minRecordsOf( state.minRecords ?? '' );
	const body = {
		...( 'saved' === source.kind
			? { sourceId: source.id }
			: { fileId: source.id } ),
		dryRun: true,
		origin: 'wizard',
		publish: state.publish,
		...( delimiter ? { delimiter } : {} ),
		...( null === minRecords ? {} : { minRecords } ),
	};
	if ( base && ! isEdited( state ) ) {
		return { ...body, templateId: base.id };
	}
	const template = draftOf( state );
	if ( template.rules?.missing ) {
		const { missing, ...rules } = template.rules;
		template.rules = rules;
	}
	return { ...body, template };
}

/** The job's name in a refusal. */
const NAME = () => __( 'The dry run', 'flux-importer' );

/** The codes a paged fetch or a job refuses a paged feed with, told as a launch tells them. */
const PAGING_CODES = [
	'TOO_MANY_PAGES',
	'PAGING_OTHER_HOST',
	'INVALID_SOURCE',
	'PARTIAL_FEED',
];

/**
 * Why the dry run could not be made or stepped. A failed fetch of the pages (`fromFetch`) happens
 * before any dry run, so it is named as the fetch (review M3).
 *
 * @param {Object} e apiFetch's error.
 * @return {string} The sentence.
 */
function why( e ) {
	const code = String( e?.code ?? '' ).toUpperCase();
	const name = e?.fromFetch
		? __( 'Fetching the pages', 'flux-importer' )
		: NAME();
	return PAGING_CODES.includes( code )
		? sprintf(
				/* translators: 1: the import's name, 2: why the action failed. */
				__( '%1$s: %2$s', 'flux-importer' ),
				name,
				launchError( code )
		  )
		: refusal( name, e );
}

/** The paging keys the Source step shows a field for. */
const PAGING_FIELDS = [
	'path',
	'param',
	'start',
	'size',
	'sizeParam',
	'maxPages',
];

/**
 * Preview (spec §5): the dry run of the draft, made once per change and stepped to its end, its
 * plan, how entries go live, and Run import, which starts the real run from the dry run.
 *
 * @return {JSX.Element} The step.
 */
export function PreviewStep() {
	const { state, dispatch } = useWizard();
	const [ problem, setProblem ] = useState( null );
	const [ starting, setStarting ] = useState( false );
	const [ retrying, setRetrying ] = useState( false );
	const startingNow = useRef( false );
	const mounted = useRef( true );
	const job = state.dryRun;
	const [ fetching, setFetching ] = useState( false );

	/**
	 * A new dry run of the draft. A saved source whose template pages is fetched again first, every
	 * page, so the dry run and the real run after it read the whole feed (WordPress Task 28).
	 *
	 * @param {Function} keepGoing Whether the step is still shown.
	 * @return {Promise<?Object>} The dry run, or null when the fetch was left.
	 */
	const makeDryRun = async ( keepGoing ) => {
		const paged = pagedFetchFor( state );
		if ( paged ) {
			setFetching( true );
			try {
				let last;
				try {
					last = await fetchSource(
						paged.id,
						() => {},
						keepGoing,
						paged.sourceBlock
					);
				} catch ( e ) {
					// The server refused the paging itself: its fields on Source say why (review I1).
					const problems = pagingProblemsOf(
						e?.data?.problems,
						PAGING_FIELDS
					);
					if (
						'invalid_source' === e?.code &&
						Object.keys( problems ).length > 0
					) {
						if ( keepGoing() ) {
							dispatch( { type: 'pagingRefused', problems } );
						}
						return null;
					}
					throw { ...e, fromFetch: true };
				}
				if ( ! last.done || ! keepGoing() ) {
					return null;
				}
				dispatch( {
					type: 'sourceFetched',
					bytes: last.bytes,
					paged: pagedBlockOf( paged.sourceBlock ),
				} );
			} finally {
				if ( mounted.current ) {
					setFetching( false );
				}
			}
		}
		return createDryRun( jobBody( state ) );
	};

	useEffect( () => {
		mounted.current = true;
		return () => {
			mounted.current = false;
		};
	}, [] );

	const stepIt = ( id ) =>
		stepToEnd( id, {
			keepGoing: () => mounted.current,
			onStep: ( step ) =>
				dispatch( { type: 'dryRunStepped', job: step } ),
		} );

	useEffect( () => {
		let live = true;
		const { generation } = state;
		( async () => {
			try {
				let current = state.dryRun;
				if ( null === state.dryRunJobId ) {
					current = await makeDryRun( () => live );
					if ( null === current ) {
						return;
					}
					if ( ! live ) {
						// Nobody steps it now: it would wait in Jobs as Checking.
						changeJob( current.id, 'cancel' ).catch( () => {} );
						return;
					}
					dispatch( {
						type: 'dryRunStarted',
						job: current,
						generation,
					} );
				}
				if ( current && isChecking( current ) ) {
					await stepToEnd( current.id, {
						keepGoing: () => live,
						onStep: ( step ) =>
							dispatch( { type: 'dryRunStepped', job: step } ),
					} );
				}
			} catch ( e ) {
				if ( live ) {
					setProblem( why( e ) );
				}
			}
		} )();
		return () => {
			live = false;
		};
		// One dry run per draft: the draft can't change while Preview shows.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ state.generation ] );

	/**
	 * A failed or paused dry run is resumed and stepped again; a cancelled one can't be, so a new
	 * one is made from the same draft (EmDash's Try again).
	 */
	const tryAgain = async () => {
		if ( ! job || retrying ) {
			return;
		}
		setRetrying( true );
		setProblem( null );
		try {
			let id = job.id;
			if ( 'cancelled' === job.status ) {
				const fresh = await makeDryRun( () => mounted.current );
				if ( null === fresh ) {
					return;
				}
				if ( ! mounted.current ) {
					changeJob( fresh.id, 'cancel' ).catch( () => {} );
					return;
				}
				dispatch( {
					type: 'dryRunStarted',
					job: fresh,
					generation: state.generation,
				} );
				id = fresh.id;
			} else {
				const resumed = await changeJob( job.id, 'resume' );
				if ( ! mounted.current ) {
					return;
				}
				dispatch( { type: 'dryRunStepped', job: resumed } );
			}
			await stepIt( id );
		} catch ( e ) {
			if ( mounted.current ) {
				setProblem( why( e ) );
			}
		} finally {
			if ( mounted.current ) {
				setRetrying( false );
			}
		}
	};

	const run = async () => {
		if ( startingNow.current || ! job ) {
			return;
		}
		startingNow.current = true;
		setStarting( true );
		setProblem( null );
		try {
			dispatch( { type: 'runStarted', job: await startJob( job.id ) } );
		} catch ( e ) {
			setProblem( refusal( NAME(), e ) );
			setStarting( false );
			startingNow.current = false;
		}
	};

	let blocked = job ? planBlocked( job ) : null;
	if ( ! job ) {
		blocked = problem
			? __( 'The dry run could not be made.', 'flux-importer' )
			: __( 'Wait for the dry run to finish.', 'flux-importer' );
	}

	const entity = state.template.target?.entity;
	let golive = null;
	if ( 'post' === entity ) {
		if ( state.template.publishAt ) {
			golive = __(
				'Entries go live as the template’s Publish at sets.',
				'flux-importer'
			);
		} else {
			golive = state.publish
				? __( 'Entries will be published.', 'flux-importer' )
				: __( 'Entries will be saved as drafts.', 'flux-importer' );
		}
	}

	const back = () => dispatch( { type: 'stepChanged', step: 'map' } );

	return (
		<div className="flux-wizard-step">
			<StepHeader
				step="preview"
				summary={ __(
					'What the import would do, record by record. Nothing is written until you run it.',
					'flux-importer'
				) }
				back="map"
				backLabel={ __( 'Back to Map', 'flux-importer' ) }
				next={ __( 'Run import', 'flux-importer' ) }
				blocked={ blocked }
				busy={ starting }
				onNext={ run }
			/>
			{ problem ? <Problem text={ problem } /> : null }
			{ job ? (
				<>
					<PlanLead job={ job } spinner={ <Spinner /> } />
					{ isStopped( job ) && ! isFinal( job ) ? (
						<p className="flux-wizard-again">
							<Button
								variant="secondary"
								isBusy={ retrying }
								disabled={ retrying }
								onClick={ tryAgain }
							>
								{ __( 'Try again', 'flux-importer' ) }
							</Button>
						</p>
					) : null }
					{ golive ? (
						<p className="flux-wizard-golive">
							{ golive }{ ' ' }
							<Button variant="link" onClick={ back }>
								{ __( 'Change in Map', 'flux-importer' ) }
							</Button>
						</p>
					) : null }
					<Plan job={ job } name={ NAME() } id="flux-wizard-plan" />
				</>
			) : null }
			{ ! job && ! problem ? (
				<p className="flux-imports-plan__checking" role="status">
					<Spinner />
					{ fetching
						? __( 'Fetching every page…', 'flux-importer' )
						: __( 'Making the dry run…', 'flux-importer' ) }
				</p>
			) : null }
		</div>
	);
}
