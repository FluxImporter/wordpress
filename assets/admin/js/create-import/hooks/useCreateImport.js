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

	const goToStep = useCallback( ( target ) => {
		const clamped = Math.min(
			LAST_STEP,
			Math.max( FIRST_STEP, Number( target ) )
		);
		setCurrentStep( clamped );
	}, [] );

	const saveAsDraft = useCallback( async () => {
		setIsSaving( true );
		setError( null );
		try {
			const created = await restClient.post( 'importers', {
				name,
				description,
				status: 'draft',
				entity_type: 'post',
			} );
			return created?.id ?? null;
		} catch ( err ) {
			setError( err );
			throw err;
		} finally {
			setIsSaving( false );
		}
	}, [ name, description ] );

	return {
		name,
		description,
		currentStep,
		status,
		isSaving,
		error,
		setName,
		setDescription,
		goToStep,
		saveAsDraft,
	};
}
