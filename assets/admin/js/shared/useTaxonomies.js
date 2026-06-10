import { useEffect, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useTaxonomies() {
	const [ taxonomies, setTaxonomies ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		let cancelled = false;
		( async () => {
			try {
				const data = await restClient.get( 'destinations/taxonomies' );
				if ( cancelled ) {
					return;
				}
				setTaxonomies( Array.isArray( data ) ? data : [] );
				setError( null );
			} catch ( err ) {
				if ( cancelled ) {
					return;
				}
				setError( err );
				setTaxonomies( [] );
			} finally {
				if ( ! cancelled ) {
					setIsLoading( false );
				}
			}
		} )();
		return () => {
			cancelled = true;
		};
	}, [] );

	return { taxonomies, isLoading, error };
}
