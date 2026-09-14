import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

/**
 * Asks the server to infer the destination and mapping shape from a sample of the source.
 *
 * `detect()` resolves with the server's result, or with null after a failure that
 * is kept in `error` — a 409 means AI is not configured, a 502 carries the
 * provider's words.
 *
 * @return {Object} `{ detect, isLoading, result, error, reset }`.
 */
export function useDetectSetup() {
	const [ isLoading, setIsLoading ] = useState( false );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const unmountedRef = useRef( false );

	useEffect( () => {
		unmountedRef.current = false;
		return () => {
			unmountedRef.current = true;
		};
	}, [] );

	const detect = useCallback( async ( payload ) => {
		setIsLoading( true );
		setResult( null );
		setError( null );
		try {
			const data = await restClient.post( 'ai/detect-setup', payload );
			if ( ! unmountedRef.current ) {
				setResult( data );
			}
			return data;
		} catch ( err ) {
			if ( ! unmountedRef.current ) {
				setError( err );
			}
			return null;
		} finally {
			if ( ! unmountedRef.current ) {
				setIsLoading( false );
			}
		}
	}, [] );

	const reset = useCallback( () => {
		setResult( null );
		setError( null );
	}, [] );

	return { detect, isLoading, result, error, reset };
}
