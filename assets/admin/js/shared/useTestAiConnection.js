import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

/**
 * Tries a provider connection with draft values; the server falls back to what is stored.
 *
 * @return {Object} `{ test, isTesting, result, error, reset }`.
 */
export function useTestAiConnection() {
	const [ isTesting, setIsTesting ] = useState( false );
	const [ result, setResult ] = useState( null );
	const [ error, setError ] = useState( null );
	const unmountedRef = useRef( false );

	useEffect( () => {
		unmountedRef.current = false;
		return () => {
			unmountedRef.current = true;
		};
	}, [] );

	const test = useCallback( async ( draft ) => {
		setIsTesting( true );
		setResult( null );
		setError( null );
		try {
			const data = await restClient.post( 'settings/ai/test', draft );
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
				setIsTesting( false );
			}
		}
	}, [] );

	const reset = useCallback( () => {
		setResult( null );
		setError( null );
	}, [] );

	return { test, isTesting, result, error, reset };
}
