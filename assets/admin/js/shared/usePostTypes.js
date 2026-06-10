import { useEffect, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function usePostTypes() {
	const [ postTypes, setPostTypes ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		let cancelled = false;
		( async () => {
			try {
				const data = await restClient.get( 'destinations/post-types' );
				if ( cancelled ) {
					return;
				}
				setPostTypes( Array.isArray( data ) ? data : [] );
				setError( null );
			} catch ( err ) {
				if ( cancelled ) {
					return;
				}
				setError( err );
				setPostTypes( [] );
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

	return { postTypes, isLoading, error };
}
