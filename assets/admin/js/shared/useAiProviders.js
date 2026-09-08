import { useEffect, useState } from '@wordpress/element';
import { restClient } from './restClient.js';

/**
 * The AI providers the server knows and whether one is configured.
 *
 * @return {Object} `{ providers, configured, provider, isLoading, error }`.
 */
export function useAiProviders() {
	const [ providers, setProviders ] = useState( [] );
	const [ configured, setConfigured ] = useState( false );
	const [ provider, setProvider ] = useState( '' );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ error, setError ] = useState( null );

	useEffect( () => {
		let cancelled = false;
		( async () => {
			try {
				const data = await restClient.get( 'ai/providers' );
				if ( cancelled ) {
					return;
				}
				setProviders(
					Array.isArray( data?.providers ) ? data.providers : []
				);
				setConfigured( true === data?.configured );
				setProvider(
					'string' === typeof data?.provider ? data.provider : ''
				);
				setError( null );
			} catch ( err ) {
				if ( cancelled ) {
					return;
				}
				setError( err );
				setProviders( [] );
				setConfigured( false );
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

	return { providers, configured, provider, isLoading, error };
}
