import { useCallback, useState } from '@wordpress/element';
import { restClient } from '../../shared/restClient.js';

const FIRST_STEP = 0;
const LAST_STEP = 4;

export function useCreateImport() {
	const [ name, setName ] = useState( '' );
	const [ description, setDescription ] = useState( '' );
	const [ currentStep, setCurrentStep ] = useState( FIRST_STEP );
	const [ status ] = useState( 'draft' );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ sourceConfig, setSourceConfig ] = useState( { type: '' } );
	const [ destinationType, setDestinationType ] = useState( '' );
	const [ postType, setPostType ] = useState( '' );
	const [ taxonomy, setTaxonomy ] = useState( '' );
	const [ filters, setFilters ] = useState( [] );
	const [ filterLogic, setFilterLogic ] = useState( 'AND' );
	const [ mapping, setMapping ] = useState( {} );

	const goToStep = useCallback( ( target ) => {
		const clamped = Math.min(
			LAST_STEP,
			Math.max( FIRST_STEP, Number( target ) )
		);
		setCurrentStep( clamped );
	}, [] );

	const setSourceType = useCallback( ( type ) => {
		setSourceConfig( { type } );
	}, [] );

	const updateSourceConfig = useCallback( ( partial ) => {
		setSourceConfig( ( prev ) => ( { ...prev, ...partial } ) );
	}, [] );

	const updateFilters = useCallback( ( next ) => {
		setFilters( Array.isArray( next ) ? next : [] );
	}, [] );

	const updateMapping = useCallback( ( next ) => {
		setMapping(
			next !== null && typeof next === 'object' && ! Array.isArray( next )
				? next
				: {}
		);
	}, [] );

	const saveAsDraft = useCallback( async () => {
		setIsSaving( true );
		setError( null );
		try {
			const entityType = destinationType || 'post';
			const fieldMapping = {
				...( mapping !== null && typeof mapping === 'object'
					? mapping
					: {} ),
				filters,
				filter_logic: filterLogic,
			};
			const payload = {
				name,
				description,
				status: 'draft',
				source_type: sourceConfig.type || '',
				source_config: sourceConfig,
				entity_type: entityType,
				post_type: 'post' === entityType ? postType || '' : '',
				unique_field: '',
				field_mapping: fieldMapping,
				settings: 'term' === entityType && taxonomy ? { taxonomy } : {},
			};
			const created = await restClient.post( 'importers', payload );
			return created?.id ?? null;
		} catch ( err ) {
			setError( err );
			throw err;
		} finally {
			setIsSaving( false );
		}
	}, [
		name,
		description,
		sourceConfig,
		filters,
		filterLogic,
		mapping,
		destinationType,
		postType,
		taxonomy,
	] );

	return {
		name,
		description,
		currentStep,
		status,
		isSaving,
		error,
		sourceConfig,
		filters,
		filterLogic,
		mapping,
		destinationType,
		postType,
		taxonomy,
		setName,
		setDescription,
		goToStep,
		setSourceType,
		updateSourceConfig,
		updateFilters,
		setFilterLogic,
		updateMapping,
		setDestinationType,
		setPostType,
		setTaxonomy,
		saveAsDraft,
	};
}
