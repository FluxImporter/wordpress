import { __ } from '@wordpress/i18n';
import { useCreateImport } from './hooks/useCreateImport.js';
import { DRAFT_PHASES, useImporterDraft } from './hooks/useImporterDraft.js';
import { PageHeader } from './components/PageHeader.jsx';
import { WizardLayout } from './components/WizardLayout.jsx';
import { StepIndicator } from './components/StepIndicator.jsx';
import { StepNavigation } from './components/StepNavigation.jsx';
import { ChooseSourceStep } from './steps/ChooseSourceStep.jsx';
import { ConfigureSourceStep } from './steps/ConfigureSourceStep.jsx';
import { FiltersStep } from './steps/FiltersStep.jsx';
import { DestinationStep } from './steps/DestinationStep.jsx';
import { MappingStep } from './steps/MappingStep.jsx';

const STEPS = [
	{
		id: 'source',
		label: __( 'Choose data source', 'flux-importer' ),
		component: ChooseSourceStep,
	},
	{
		id: 'configure',
		label: __( 'Configure source', 'flux-importer' ),
		component: ConfigureSourceStep,
	},
	{
		id: 'filters',
		label: __( 'Filters', 'flux-importer' ),
		component: FiltersStep,
	},
	{
		id: 'destination',
		label: __( 'Set destination', 'flux-importer' ),
		component: DestinationStep,
	},
	{
		id: 'mapping',
		label: __( 'Map fields', 'flux-importer' ),
		component: MappingStep,
	},
];

const LAST_STEP = STEPS.length - 1;

function propsForStep( index, wizard ) {
	if ( 0 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			onSelect: wizard.setSourceType,
		};
	}
	if ( 1 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			updateSourceConfig: wizard.updateSourceConfig,
			destinationType: wizard.destinationType,
			postType: wizard.postType,
			taxonomy: wizard.taxonomy,
			mapping: wizard.mapping,
			setDestinationType: wizard.setDestinationType,
			setPostType: wizard.setPostType,
			setTaxonomy: wizard.setTaxonomy,
			updateMapping: wizard.updateMapping,
		};
	}
	if ( 2 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			filters: wizard.filters,
			filterLogic: wizard.filterLogic,
			updateFilters: wizard.updateFilters,
			setFilterLogic: wizard.setFilterLogic,
		};
	}
	if ( 3 === index ) {
		return {
			destinationType: wizard.destinationType,
			postType: wizard.postType,
			taxonomy: wizard.taxonomy,
			onDestinationTypeChange: wizard.setDestinationType,
			onPostTypeChange: wizard.setPostType,
			onTaxonomyChange: wizard.setTaxonomy,
		};
	}
	if ( 4 === index ) {
		return {
			sourceConfig: wizard.sourceConfig,
			filters: wizard.filters,
			filterLogic: wizard.filterLogic,
			destinationType: wizard.destinationType,
			postType: wizard.postType,
			taxonomy: wizard.taxonomy,
			mapping: wizard.mapping,
			updateMapping: wizard.updateMapping,
		};
	}
	return {};
}

/**
 * The wizard itself, mounted only once its starting state is known.
 *
 * Kept separate from CreateImportPage because useCreateImport() takes the seed
 * as an initial value: a hook cannot be called conditionally, so mounting this
 * while the importer is still loading would start the wizard empty and leave
 * the loaded row with nowhere to go.
 *
 * @param {Object}      props            Component props.
 * @param {string}      props.importerId Importer being edited, or '' when creating.
 * @param {boolean}     props.isEditing  True when an existing importer is open.
 * @param {Object|null} props.seed       Wizard-shaped state from useImporterDraft.
 * @return {JSX.Element} The wizard.
 */
function WizardScreen( { importerId, isEditing, seed } ) {
	const wizard = useCreateImport( seed, importerId );
	const ActiveStep = STEPS[ wizard.currentStep ].component;
	const stepProps = propsForStep( wizard.currentStep, wizard );

	const handleSave = async () => {
		try {
			if ( isEditing ) {
				// An edit stays put: the row is already in the list, and
				// bouncing to the list would hide the save's own 422.
				await wizard.saveChanges();
				return;
			}
			const id = await wizard.saveAsDraft();
			if ( id ) {
				window.location.href =
					'admin.php?page=flux-importer&created=' +
					encodeURIComponent( id );
			}
		} catch ( err ) {
			// Rendered by PageHeader from wizard.error / wizard.validationErrors.
			// Editing deliberately does not navigate, so this is the only signal
			// the user gets that the save failed.
		}
	};

	return (
		<div className="p-6">
			<PageHeader
				name={ wizard.name }
				description={ wizard.description }
				status={ wizard.status }
				isSaving={ wizard.isSaving }
				isEditing={ isEditing }
				validationErrors={ wizard.validationErrors }
				saveError={ wizard.error }
				onNameChange={ wizard.setName }
				onDescriptionChange={ wizard.setDescription }
				onSave={ handleSave }
			/>
			<WizardLayout
				indicator={
					<StepIndicator
						steps={ STEPS }
						currentStep={ wizard.currentStep }
						onGoToStep={ wizard.goToStep }
					/>
				}
				content={
					<>
						<ActiveStep { ...stepProps } />
						<StepNavigation
							currentStep={ wizard.currentStep }
							lastStep={ LAST_STEP }
							onPrev={ () =>
								wizard.goToStep( wizard.currentStep - 1 )
							}
							onNext={ () =>
								wizard.goToStep( wizard.currentStep + 1 )
							}
						/>
					</>
				}
			/>
		</div>
	);
}

/**
 * Serves both the create and the edit screen.
 *
 * With no importerId this is the create wizard and renders immediately. With
 * one it first loads the stored importer, then hands it to the wizard as a
 * seed; the load phases are handled here rather than inside the wizard so a
 * missing or unreachable importer never renders a half-populated form.
 *
 * @param {Object} props            Component props.
 * @param {string} props.importerId Importer to edit; '' on the create screen, and
 *                                  also when the edit screen is opened without one.
 * @param {string} props.mode       'create' or 'edit' — set by the mount point.
 * @return {JSX.Element} The page.
 */
export function CreateImportPage( { importerId = '', mode = 'create' } ) {
	// Which screen this is comes from the mount point, not from whether an id
	// happens to be present. Deriving it from the id alone turns a bookmarked
	// admin.php?page=flux-importer-edit into a create form whose Save button
	// silently POSTs a duplicate importer.
	const isEditing = 'edit' === mode;
	const draft = useImporterDraft( importerId );

	if ( isEditing && DRAFT_PHASES.LOADING === draft.phase ) {
		return (
			<div className="p-6">
				<p className="text-gray-600">
					{ __( 'Loading importer…', 'flux-importer' ) }
				</p>
			</div>
		);
	}

	if ( isEditing && DRAFT_PHASES.NOT_FOUND === draft.phase ) {
		return (
			<div className="p-6">
				<p role="alert" className="mb-3 text-gray-800">
					{ importerId
						? __(
								'That importer no longer exists.',
								'flux-importer'
						  )
						: __( 'Choose an importer to edit.', 'flux-importer' ) }
				</p>
				<a
					href="admin.php?page=flux-importer"
					className="text-blue-600 hover:underline"
				>
					{ __( 'Back to all importers', 'flux-importer' ) }
				</a>
			</div>
		);
	}

	if ( isEditing && DRAFT_PHASES.ERROR === draft.phase ) {
		return (
			<div className="p-6">
				<p role="alert" className="mb-3 text-red-700">
					{ draft.error?.message ??
						__( 'Could not load this importer.', 'flux-importer' ) }
				</p>
				<button
					type="button"
					onClick={ draft.reload }
					className="rounded bg-blue-600 px-4 py-2 text-sm text-white"
				>
					{ __( 'Retry', 'flux-importer' ) }
				</button>
			</div>
		);
	}

	return (
		<WizardScreen
			importerId={ importerId }
			isEditing={ isEditing }
			seed={ draft.seed }
		/>
	);
}
