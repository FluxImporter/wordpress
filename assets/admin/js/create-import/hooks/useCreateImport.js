import { useCallback, useState } from '@wordpress/element';
import { restClient } from '../../shared/restClient.js';
import { toValidationList } from '../../shared/toValidationList.js';

const FIRST_STEP = 0;
const LAST_STEP = 4;

/**
 * Holds the five-step wizard's state and saves it.
 *
 * Both arguments are optional so the create flow can keep calling this with none:
 * a seed pre-fills every field from a stored importer, and an id switches the save
 * verb from POST to PATCH.
 *
 * @param {Object|null} seed       Wizard-shaped state from useImporterDraft, or null.
 * @param {string}      importerId Importer being edited, or '' when creating.
 * @return {Object} Wizard state and actions.
 */
export function useCreateImport( seed = null, importerId = '' ) {
	const [ name, setName ] = useState( seed?.name ?? '' );
	const [ description, setDescription ] = useState( seed?.description ?? '' );
	const [ currentStep, setCurrentStep ] = useState( FIRST_STEP );
	const [ status ] = useState( seed?.status ?? 'draft' );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ validationErrors, setValidationErrors ] = useState( [] );
	const [ sourceConfig, setSourceConfig ] = useState(
		seed?.sourceConfig ?? { type: '' }
	);
	const [ destinationType, setDestinationType ] = useState(
		seed?.destinationType ?? ''
	);
	const [ postType, setPostType ] = useState( seed?.postType ?? '' );
	const [ taxonomy, setTaxonomy ] = useState( seed?.taxonomy ?? '' );
	const [ filters, setFilters ] = useState( seed?.filters ?? [] );
	const [ filterLogic, setFilterLogic ] = useState(
		seed?.filterLogic ?? 'AND'
	);
	const [ mapping, setMapping ] = useState( seed?.mapping ?? {} );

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

	/**
	 * The half of the request body that create and edit agree on.
	 *
	 * Shared so the two verbs cannot drift: anything one of them sends and the
	 * other does not is a field the edit flow would silently wipe on save.
	 *
	 * @return {Object} Importer payload without status.
	 */
	const buildPayload = useCallback( () => {
		const entityType = destinationType || 'post';
		return {
			name,
			description,
			source_type: sourceConfig.type || '',
			source_config: sourceConfig,
			entity_type: entityType,
			post_type: 'post' === entityType ? postType || '' : '',
			field_mapping: {
				...( mapping !== null && typeof mapping === 'object'
					? mapping
					: {} ),
				filters,
				filter_logic: filterLogic,
			},
			settings: 'term' === entityType && taxonomy ? { taxonomy } : {},
		};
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

	const saveAsDraft = useCallback( async () => {
		setIsSaving( true );
		setError( null );
		setValidationErrors( [] );
		try {
			// unique_field is the legacy singular column; identity now travels in
			// field_mapping.unique_fields and UniqueFieldResolver prefers it.
			const created = await restClient.post( 'importers', {
				...buildPayload(),
				status: 'draft',
				unique_field: '',
			} );
			return created?.id ?? null;
		} catch ( err ) {
			setError( err );
			setValidationErrors( toValidationList( err?.data?.errors ) );
			throw err;
		} finally {
			setIsSaving( false );
		}
	}, [ buildPayload ] );

	/**
	 * Saves an existing importer.
	 *
	 * status is deliberately absent from the payload: update() re-validates a
	 * published row and never changes status itself, so a published importer
	 * stays published and an edit cannot silently unpublish it.
	 *
	 * @return {Promise<string|null>} The saved id, or null when not editing.
	 */
	const saveChanges = useCallback( async () => {
		if ( ! importerId ) {
			return null;
		}
		setIsSaving( true );
		setError( null );
		setValidationErrors( [] );
		try {
			const saved = await restClient.patch(
				`importers/${ importerId }`,
				buildPayload()
			);
			return saved?.id ?? importerId;
		} catch ( err ) {
			setError( err );
			setValidationErrors( toValidationList( err?.data?.errors ) );
			throw err;
		} finally {
			setIsSaving( false );
		}
	}, [ buildPayload, importerId ] );

	return {
		name,
		description,
		currentStep,
		status,
		isSaving,
		error,
		validationErrors,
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
		saveChanges,
	};
}
