import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

export function useDetectRecordPath() {
	const [ detected, setDetected ] = useState( '' );
	const [ isDetecting, setIsDetecting ] = useState( false );
	const [ error, setError ] = useState( null );
	const cancelledRef = useRef( false );

	useEffect( () => {
		return () => {
			cancelledRef.current = true;
		};
	}, [] );

	const run = useCallback( async ( { type, config } ) => {
		setIsDetecting( true );
		setError( null );
		try {
			const response = await restClient.post( 'detect-record-path', {
				type,
				config,
			} );
			if ( cancelledRef.current ) {
				return;
			}
			let path = '';
			if ( typeof response === 'string' ) {
				path = response;
			} else if ( typeof response?.path === 'string' ) {
				path = response.path;
			}
			setDetected( path );
		} catch ( err ) {
			if ( cancelledRef.current ) {
				return;
			}
			setError( err );
			setDetected( '' );
		} finally {
			if ( ! cancelledRef.current ) {
				setIsDetecting( false );
			}
		}
	}, [] );

	return { detected, isDetecting, error, run };
}
