import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useMappingPreview() {
	const [ preview, setPreview ] = useState( [] );
	const [ isLoading, setIsLoading ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );
	const sequenceRef = useRef( 0 );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	const run = useCallback( async ( payload ) => {
		sequenceRef.current += 1;
		const mySeq = sequenceRef.current;
		setIsLoading( true );
		setError( null );
		try {
			const response = await restClient.post(
				'preview-mapping',
				payload
			);
			if ( cancelledRef.current || mySeq !== sequenceRef.current ) {
				return;
			}
			setPreview( Array.isArray( response ) ? response : [] );
		} catch ( err ) {
			if ( cancelledRef.current || mySeq !== sequenceRef.current ) {
				return;
			}
			setError( err );
			setPreview( [] );
		} finally {
			if ( ! cancelledRef.current && mySeq === sequenceRef.current ) {
				setIsLoading( false );
			}
		}
	}, [] );

	return { preview, isLoading, error, run };
}
