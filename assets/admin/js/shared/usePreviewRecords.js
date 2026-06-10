import { useCallback, useRef, useState, useEffect } from '@wordpress/element';
import { restClient } from './restClient.js';

export function usePreviewRecords() {
	const [ records, setRecords ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	const run = useCallback( async ( { type, config, limit } ) => {
		setIsLoading( true );
		setError( null );
		try {
			const response = await restClient.post( 'preview-records', {
				type,
				config,
				limit,
			} );
			if ( cancelledRef.current ) {
				return;
			}
			let next = [];
			if ( Array.isArray( response ) ) {
				next = response;
			} else if ( Array.isArray( response?.records ) ) {
				next = response.records;
			}
			setRecords( next );
		} catch ( err ) {
			if ( cancelledRef.current ) {
				return;
			}
			setError( err );
			setRecords( [] );
		} finally {
			if ( ! cancelledRef.current ) {
				setIsLoading( false );
			}
		}
	}, [] );

	return { records, isLoading, error, run };
}
