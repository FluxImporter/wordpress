import { useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useTransforms() {
	const [ transforms, setTransforms ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		( async () => {
			try {
				const response = await restClient.get( 'transforms' );
				if ( cancelledRef.current ) {
					return;
				}
				setTransforms( Array.isArray( response ) ? response : [] );
			} catch ( err ) {
				if ( cancelledRef.current ) {
					return;
				}
				setError( err );
				setTransforms( [] );
			} finally {
				if ( ! cancelledRef.current ) {
					setIsLoading( false );
				}
			}
		} )();
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	return { transforms, isLoading, error };
}
