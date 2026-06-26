import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useFilterRecords() {
	const [ filtered, setFiltered ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	const run = useCallback( async ( { records, filters, logic } ) => {
		setIsLoading( true );
		setError( null );
		try {
			const response = await restClient.post( 'filter-records', {
				records,
				filters,
				logic,
			} );
			if ( cancelledRef.current ) {
				return;
			}
			setFiltered( Array.isArray( response ) ? response : [] );
		} catch ( err ) {
			if ( cancelledRef.current ) {
				return;
			}
			setError( err );
			setFiltered( [] );
		} finally {
			if ( ! cancelledRef.current ) {
				setIsLoading( false );
			}
		}
	}, [] );

	return { filtered, isLoading, error, run };
}
