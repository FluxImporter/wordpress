import { useEffect, useMemo, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { TitleSourcePicker } from '../components/TitleSourcePicker.jsx';
import { ContentTemplateEditor } from '../components/ContentTemplateEditor.jsx';
import { UniqueFieldsPicker } from '../components/UniqueFieldsPicker.jsx';
import { MappingRulesEditor } from '../components/MappingRulesEditor.jsx';
import { MappingPreview } from '../components/MappingPreview.jsx';
import { SuggestMappingsButton } from '../components/SuggestMappingsButton.jsx';
import { SuggestionSummary } from '../components/SuggestionSummary.jsx';
import { ConfirmDialog } from '../../shared/ConfirmDialog.jsx';
import { useSourceFields } from '../../shared/useSourceFields.js';
import { useTransforms } from '../../shared/useTransforms.js';
import { useMappingPreview } from '../../shared/useMappingPreview.js';
import { useSuggestMappings } from '../../shared/useSuggestMappings.js';
import { readAiConfigured } from '../../shared/readAiConfigured.js';

const DEBOUNCE_MS = 300;
const DEFAULT_TRANSFORMS = [
	'trim',
	'lowercase',
	'uppercase',
	'strip_tags',
	'absint',
	'intval',
	'to_bool',
];
const RESERVED_KEYS = new Set( [
	'title_source',
	'content_template',
	'unique_fields',
	'filters',
	'filter_logic',
	'post_type',
	'unique_field',
	'importer_id',
] );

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

function mappingToRules( mapping ) {
	if ( ! mapping || typeof mapping !== 'object' ) {
		return [];
	}
	const rules = [];
	Object.entries( mapping ).forEach( ( [ key, rule ], index ) => {
		if ( RESERVED_KEYS.has( key ) ) {
			return;
		}
		let destination = '';
		let transform = '';
		if ( typeof rule === 'string' ) {
			destination = rule;
		} else if ( rule && typeof rule === 'object' ) {
			destination = rule.field ?? '';
			transform = rule.transform ?? '';
		}
		rules.push( {
			id: `rule-${ index }`,
			source: key,
			destination,
			transform,
		} );
	} );
	return rules;
}

function rulesToMapping( rules, reserved ) {
	const out = { ...reserved };
	if ( ! Array.isArray( rules ) ) {
		return out;
	}
	rules.forEach( ( rule ) => {
		if ( ! rule || ! rule.source ) {
			return;
		}
		const nextRule =
			rule.transform && rule.transform !== ''
				? { field: rule.destination, transform: rule.transform }
				: { field: rule.destination };
		out[ rule.source ] = nextRule;
	} );
	return out;
}

/**
 * Pulls the reserved keys out of a mapping so rulesToMapping() can put them back.
 *
 * Driven by RESERVED_KEYS rather than a hand-written list: mappingToRules() skips
 * every reserved key, so anything this misses is silently dropped the next time a
 * rule changes — which in the edit flow means losing the user's filters.
 *
 * @param {Object} mapping Stored field mapping.
 * @return {Object} Just the reserved entries that are present.
 */
function pickReservedFromMapping( mapping ) {
	const out = {};
	if ( ! mapping || typeof mapping !== 'object' ) {
		return out;
	}
	RESERVED_KEYS.forEach( ( key ) => {
		if ( undefined !== mapping[ key ] ) {
			out[ key ] = mapping[ key ];
		}
	} );
	return out;
}

export function MappingStep( {
	sourceConfig,
	filters,
	filterLogic,
	destinationType,
	postType,
	taxonomy,
	mapping,
	updateMapping,
} ) {
	const canWork = isRunnable( sourceConfig ) && !! destinationType;

	const sourceFields = useSourceFields(
		canWork ? sourceConfig : { type: '' },
		filters,
		filterLogic
	);
	const transformsHook = useTransforms();
	const previewHook = useMappingPreview();
	const suggestion = useSuggestMappings();
	const [ confirmingReplace, setConfirmingReplace ] = useState( false );
	const [ emptyAnswer, setEmptyAnswer ] = useState( false );
	const aiConfigured = readAiConfigured();

	const transforms =
		transformsHook.error || transformsHook.transforms.length === 0
			? DEFAULT_TRANSFORMS
			: transformsHook.transforms;

	const rules = useMemo( () => mappingToRules( mapping ), [ mapping ] );
	const reserved = pickReservedFromMapping( mapping );

	const entityType = destinationType || 'post';

	const sourceConfigKey = JSON.stringify( sourceConfig );
	const filtersKey = JSON.stringify( filters );
	const mappingKey = JSON.stringify( mapping );

	// Debounced live preview.
	useEffect( () => {
		if ( ! canWork ) {
			return undefined;
		}
		if ( ! mapping || Object.keys( mapping ).length === 0 ) {
			return undefined;
		}
		const handle = setTimeout( () => {
			previewHook.run( {
				source_type: sourceConfig.type,
				source_config: sourceConfig,
				filters,
				filter_logic: filterLogic,
				mapping,
				entity_type: entityType,
				limit: 3,
			} );
		}, DEBOUNCE_MS );
		return () => clearTimeout( handle );
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [
		canWork,
		sourceConfigKey,
		filtersKey,
		filterLogic,
		mappingKey,
		entityType,
	] );

	const applySuggestion = ( result ) => {
		if ( ! result ) {
			return;
		}
		const hasMappings =
			Array.isArray( result.mappings ) && result.mappings.length > 0;
		const hasUniqueFields =
			Array.isArray( result.unique_fields ) &&
			result.unique_fields.length > 0;
		const hasAnything =
			hasMappings ||
			!! result.title_source ||
			!! result.content_template ||
			hasUniqueFields;
		if ( ! hasAnything ) {
			setEmptyAnswer( true );
			return;
		}
		const nextRules = ( result.mappings || [] ).map( ( m, index ) => ( {
			id: `ai-${ index }`,
			source: m.source,
			destination: m.destination,
			transform: m.transform || '',
		} ) );
		const nextReserved = { ...reserved };
		if ( result.title_source ) {
			nextReserved.title_source = result.title_source;
		}
		if ( result.content_template ) {
			nextReserved.content_template = result.content_template;
		}
		if ( hasUniqueFields ) {
			nextReserved.unique_fields = result.unique_fields;
		}
		updateMapping( rulesToMapping( nextRules, nextReserved ) );
	};

	const runSuggestion = async () => {
		setConfirmingReplace( false );
		setEmptyAnswer( false );
		const result = await suggestion.suggest( {
			sample_records: sourceFields.records.slice( 0, 10 ),
			source_fields: sourceFields.fields,
			entity_type: entityType,
			post_type: postType || '',
			taxonomy: taxonomy || '',
		} );
		applySuggestion( result );
	};

	const handleSuggestClick = () => {
		const hasReservedValues =
			!! reserved.title_source ||
			!! reserved.content_template ||
			( Array.isArray( reserved.unique_fields ) &&
				reserved.unique_fields.length > 0 );
		if ( rules.length > 0 || hasReservedValues ) {
			setConfirmingReplace( true );
			return;
		}
		runSuggestion();
	};

	if ( ! canWork ) {
		return (
			<div>
				<h2 className="mb-2 text-lg font-semibold">
					{ __( 'Map fields', 'flux-importer' ) }
				</h2>
				<p className="text-gray-600">
					{ __(
						'Complete steps 2 and 4 first — this step needs a runnable source and a chosen destination.',
						'flux-importer'
					) }
				</p>
			</div>
		);
	}

	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Map fields', 'flux-importer' ) }
			</h2>
			<p className="text-sm text-gray-600">
				{ __(
					'Wire source fields to destination fields. The preview shows the first 3 records after filtering.',
					'flux-importer'
				) }
			</p>

			{ sourceFields.error && (
				<div
					role="alert"
					className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					{ sourceFields.error.message ||
						__(
							'Could not discover source fields.',
							'flux-importer'
						) }
				</div>
			) }

			<TitleSourcePicker
				value={ reserved.title_source ?? '' }
				onChange={ ( next ) => {
					suggestion.reset();
					setEmptyAnswer( false );
					updateMapping( { ...mapping, title_source: next } );
				} }
				fields={ sourceFields.fields }
			/>

			<ContentTemplateEditor
				value={ reserved.content_template ?? '' }
				onChange={ ( next ) => {
					suggestion.reset();
					setEmptyAnswer( false );
					updateMapping( { ...mapping, content_template: next } );
				} }
				fields={ sourceFields.fields }
			/>

			<UniqueFieldsPicker
				value={ reserved.unique_fields ?? [] }
				onChange={ ( next ) => {
					suggestion.reset();
					setEmptyAnswer( false );
					updateMapping( { ...mapping, unique_fields: next } );
				} }
				fields={ sourceFields.fields }
			/>

			<MappingRulesEditor
				rules={ rules }
				fields={ sourceFields.fields }
				transforms={ transforms }
				entityType={ entityType }
				postType={ postType }
				onChange={ ( nextRules ) => {
					suggestion.reset();
					setEmptyAnswer( false );
					updateMapping( rulesToMapping( nextRules, reserved ) );
				} }
			/>

			<SuggestMappingsButton
				aiConfigured={ aiConfigured }
				isLoading={ suggestion.isLoading }
				onClick={ handleSuggestClick }
			/>
			{ suggestion.error && (
				<div
					role="alert"
					className="mt-3 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					{ suggestion.error.message ||
						__( 'Could not get a suggestion.', 'flux-importer' ) }
					{ 409 === suggestion.error.status && (
						<>
							{ ' ' }
							<a
								href="admin.php?page=flux-importer-settings"
								className="underline"
							>
								{ __( 'Open Settings', 'flux-importer' ) }
							</a>
						</>
					) }
				</div>
			) }
			{ emptyAnswer && (
				<div
					role="alert"
					className="mt-3 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
				>
					{ __(
						'The suggestion had nothing to apply.',
						'flux-importer'
					) }
				</div>
			) }
			<SuggestionSummary result={ suggestion.result } />
			{ confirmingReplace && (
				<ConfirmDialog
					title={ __(
						'Replace the current mappings?',
						'flux-importer'
					) }
					body={ __(
						'The suggestion replaces every mapping rule, the title source and the unique fields on this step.',
						'flux-importer'
					) }
					confirmLabel={ __( 'Replace', 'flux-importer' ) }
					onConfirm={ runSuggestion }
					onCancel={ () => setConfirmingReplace( false ) }
				/>
			) }

			<MappingPreview
				preview={ previewHook.preview }
				isLoading={ previewHook.isLoading }
				error={ previewHook.error }
			/>
		</div>
	);
}
