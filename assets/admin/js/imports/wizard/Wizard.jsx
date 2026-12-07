import { Button } from '@wordpress/components';
import {
	useCallback,
	useEffect,
	useMemo,
	useReducer,
	useRef,
	useState,
} from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { changeJob } from '../home/jobs/api.js';
import { HOME_URL } from '../home/links.js';
import { MarkIcon } from '../ui/icons.jsx';
import { isChecking } from '../ui/Plan.jsx';
import {
	postTypes as readPostTypes,
	taxonomies as readTaxonomies,
} from './api.js';
import { MapStep } from './map/MapStep.jsx';
import { PreviewStep } from './preview/PreviewStep.jsx';
import { RunStep } from './run/RunStep.jsx';
import { SourceStep } from './source/SourceStep.jsx';
import { initialState, reachable, reducer, STEPS } from './state.js';
import { stepLabel, useWizard, WizardContext } from './context.js';
import { useSample } from './useSample.js';

/**
 * The step bar (Wizard.dc.html): an ordered list, the current step marked, a step reached before
 * a button back to it.
 *
 * @return {JSX.Element} The bar.
 */
function StepBar() {
	const { state, dispatch } = useWizard();
	const can = reachable( state );
	const at = STEPS.indexOf( state.step );
	return (
		<nav aria-label={ __( 'Steps', 'flux-importer' ) }>
			<ol className="flux-wizard-steps">
				{ STEPS.map( ( step, i ) => {
					const current = step === state.step;
					const mark = i < at ? '✓' : String( i + 1 );
					const content = (
						<>
							<span
								className="flux-wizard-steps__mark"
								aria-hidden="true"
							>
								{ mark }
							</span>
							<span className="flux-wizard-steps__label">
								{ stepLabel( step ) }
							</span>
						</>
					);
					let cls = 'flux-wizard-steps__step';
					if ( current ) {
						cls += ' is-current';
					} else if ( i < at ) {
						cls += ' is-done';
					}
					return (
						<li
							key={ step }
							className={ cls }
							aria-current={ current ? 'step' : undefined }
						>
							{ ! current &&
							can[ step ] &&
							'run' !== state.step ? (
								<Button
									variant="link"
									className="flux-wizard-steps__link"
									onClick={ () =>
										dispatch( {
											type: 'stepChanged',
											step,
										} )
									}
								>
									{ content }
								</Button>
							) : (
								<span className="flux-wizard-steps__link">
									{ content }
								</span>
							) }
						</li>
					);
				} ) }
			</ol>
		</nav>
	);
}

/**
 * Asks the browser to confirm leaving while the draft has changes and no import runs.
 *
 * @param {boolean} active Whether to ask.
 */
function useUnloadGuard( active ) {
	useEffect( () => {
		if ( ! active ) {
			return undefined;
		}
		const onBeforeUnload = ( e ) => {
			e.preventDefault();
			e.returnValue = '';
		};
		window.addEventListener( 'beforeunload', onBeforeUnload );
		return () =>
			window.removeEventListener( 'beforeunload', onBeforeUnload );
	}, [ active ] );
}

/** The site's post types and public taxonomies, read once. */
function useDestinations() {
	const [ lists, setLists ] = useState( {
		postTypes: [],
		taxonomies: [],
		ready: false,
	} );
	useEffect( () => {
		let live = true;
		Promise.all( [ readPostTypes(), readTaxonomies() ] )
			.then( ( [ types, taxes ] ) => {
				if ( live ) {
					setLists( {
						postTypes: Array.isArray( types ) ? types : [],
						taxonomies: Array.isArray( taxes ) ? taxes : [],
						ready: true,
					} );
				}
			} )
			.catch( () => {
				if ( live ) {
					setLists( ( l ) => ( { ...l, ready: true } ) );
				}
			} );
		return () => {
			live = false;
		};
	}, [] );
	return lists;
}

const STEP_COMPONENTS = {
	source: SourceStep,
	map: MapStep,
	preview: PreviewStep,
	run: RunStep,
};

/**
 * The New import wizard (spec §1-§2): the title, Cancel (See all imports on Run), the step bar, and
 * the current step. `?template=` preselects a saved template on Source, once. "New import" on a
 * finished run starts again from an empty draft.
 *
 * @return {JSX.Element} The page.
 */
export function Wizard() {
	const [ round, setRound ] = useState( 0 );
	const [ template ] = useState( () =>
		new URLSearchParams( window.location.search ).get( 'template' )
	);
	const restart = useCallback( () => setRound( ( n ) => n + 1 ), [] );
	return (
		<OpenedWizard
			key={ round }
			template={ 0 === round ? template : null }
			restart={ restart }
			focusHeading={ round > 0 }
		/>
	);
}

function OpenedWizard( { template, restart, focusHeading } ) {
	const [ state, dispatch ] = useReducer( reducer, initialState );
	const destinations = useDestinations();
	const sampling = useSample( state, dispatch );
	const heading = useRef( null );
	const shown = useRef( state.step );

	// A wizard job is driven by this page alone: leaving mid-run leaves it running in Jobs.
	const running =
		null !== state.run &&
		[ 'created', 'running' ].includes( state.run.status );
	useUnloadGuard( ( state.dirty && null === state.runJobId ) || running );

	// A dry run the draft dropped while it still checked is cancelled, so it does not wait in Jobs.
	const checkingId = useRef( null );
	useEffect( () => {
		const before = checkingId.current;
		if ( null !== before && before !== state.dryRunJobId ) {
			changeJob( before, 'cancel' ).catch( () => {} );
		}
		checkingId.current =
			state.dryRun && isChecking( state.dryRun ) ? state.dryRun.id : null;
	}, [ state.dryRunJobId, state.dryRun ] );

	useEffect( () => {
		if ( focusHeading ) {
			heading.current?.focus();
		}
	}, [ focusHeading ] );

	useEffect( () => {
		if ( shown.current === state.step ) {
			return;
		}
		shown.current = state.step;
		heading.current?.focus();
	}, [ state.step ] );

	const value = useMemo(
		() => ( {
			state,
			dispatch,
			destinations,
			sampling,
			heading,
			template,
			restart,
		} ),
		[ state, destinations, sampling, template, restart ]
	);

	const Step = STEP_COMPONENTS[ state.step ];
	return (
		<WizardContext.Provider value={ value }>
			<div className="flux-imports flux-wizard">
				<div className="flux-wizard__title">
					<h1 className="wp-heading-inline flux-imports-title">
						<MarkIcon />
						{ __( 'New import', 'flux-importer' ) }
					</h1>
					<a className="page-title-action" href={ HOME_URL }>
						{ 'run' === state.step
							? __( 'See all imports', 'flux-importer' )
							: __( 'Cancel', 'flux-importer' ) }
					</a>
				</div>
				<hr className="wp-header-end" />
				<StepBar />
				<Step />
			</div>
		</WizardContext.Provider>
	);
}
