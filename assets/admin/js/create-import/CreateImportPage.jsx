import { __ } from '@wordpress/i18n';
import { useCreateImport } from './hooks/useCreateImport.js';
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

export function CreateImportPage() {
	const wizard = useCreateImport();
	const ActiveStep = STEPS[ wizard.currentStep ].component;
	const stepProps = propsForStep( wizard.currentStep, wizard );

	const handleSaveDraft = async () => {
		try {
			const id = await wizard.saveAsDraft();
			if ( id ) {
				window.location.href =
					'admin.php?page=flux-importer&created=' +
					encodeURIComponent( id );
			}
		} catch ( err ) {
			// Error already on wizard.error; redirect skipped intentionally.
		}
	};

	return (
		<div className="p-6">
			<PageHeader
				name={ wizard.name }
				description={ wizard.description }
				status={ wizard.status }
				isSaving={ wizard.isSaving }
				onNameChange={ wizard.setName }
				onDescriptionChange={ wizard.setDescription }
				onSaveDraft={ handleSaveDraft }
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
