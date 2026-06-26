import { useEffect } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { FilterRulesEditor } from '../components/FilterRulesEditor.jsx';
import { FilterPreview } from '../components/FilterPreview.jsx';
import { usePreviewRecords } from '../../shared/usePreviewRecords.js';
import { useFilterRecords } from '../../shared/useFilterRecords.js';

const DEBOUNCE_MS = 300;

function isRunnable( sourceConfig ) {
	const type = sourceConfig?.type ?? '';
	if ( type === 'api' ) {
		return !! sourceConfig.url;
	}
	if ( type === 'file' ) {
		return !! sourceConfig.file_id;
	}
	return false;
}

export function FiltersStep( {
	sourceConfig,
	filters,
	filterLogic,
	updateFilters,
	setFilterLogic,
} ) {
	const preview = usePreviewRecords();
	const filter = useFilterRecords();

	const canFetch = isRunnable( sourceConfig );

	// Fetch the sample once on mount when source is runnable.
	useEffect( () => {
		if ( canFetch ) {
			preview.run( {
				type: sourceConfig.type,
				config: sourceConfig,
				limit: 25,
			} );
		}
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ canFetch ] );

	// Debounced filter-records call whenever filters / logic / sample change.
	useEffect( () => {
		if ( ! canFetch || preview.records.length === 0 ) {
			return undefined;
		}
		const handle = setTimeout( () => {
			filter.run( {
				records: preview.records,
				filters,
				logic: filterLogic,
			} );
		}, DEBOUNCE_MS );
		return () => clearTimeout( handle );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [ preview.records, filters, filterLogic ] );

	if ( ! canFetch ) {
		return (
			<div>
				<h2 className="mb-2 text-lg font-semibold">
					{ __( 'Filters', 'flux-importer' ) }
				</h2>
				<p className="text-gray-600">
					{ __(
						'Configure your source first. Go back to Step 2 to set up the data source you want to filter.',
						'flux-importer'
					) }
				</p>
			</div>
		);
	}

	if ( preview.error ) {
		return (
			<div>
				<h2 className="mb-2 text-lg font-semibold">
					{ __( 'Filters', 'flux-importer' ) }
				</h2>
				<div
					role="alert"
					className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					{ preview.error.message ||
						__( 'Could not load sample.', 'flux-importer' ) }
				</div>
			</div>
		);
	}

	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Filters', 'flux-importer' ) }
			</h2>
			<p className="text-sm text-gray-600">
				{ __(
					'Add rules to narrow which records will be imported. Sample of 25 records used for preview.',
					'flux-importer'
				) }
			</p>

			<FilterRulesEditor
				value={ filters }
				onChange={ updateFilters }
				logic={ filterLogic }
				onLogicChange={ setFilterLogic }
			/>

			<FilterPreview
				total={ preview.records.length }
				filtered={ filter.filtered }
				isLoading={ filter.isLoading }
				error={ filter.error }
				hasRun={
					filters.length > 0 ||
					filter.isLoading ||
					!! filter.error ||
					filter.filtered.length > 0
				}
			/>
		</div>
	);
}
