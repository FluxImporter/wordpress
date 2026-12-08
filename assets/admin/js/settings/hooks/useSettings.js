import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { restClient } from '../../shared/restClient.js';

export const SETTINGS_PHASES = {
	LOADING: 'loading',
	READY: 'ready',
	ERROR: 'error',
};

const EMPTY = { values: {}, locked: [], secrets: {}, agent: null };

/**
 * Normalises a settings envelope from the REST API so every part is present.
 *
 * @param {Object} payload Raw `data` from GET/PATCH settings or POST settings/reset.
 * @return {Object} `{ values, locked, secrets, agent }`; `agent` is the agent access
 *                  view, or null when the server sends none.
 */
export function normalizeEnvelope( payload ) {
	const source = payload && 'object' === typeof payload ? payload : {};
	return {
		values:
			source.values && 'object' === typeof source.values
				? source.values
				: {},
		locked: Array.isArray( source.locked ) ? source.locked : [],
		secrets:
			source.secrets && 'object' === typeof source.secrets
				? source.secrets
				: {},
		agent:
			source.agent && 'object' === typeof source.agent
				? source.agent
				: null,
	};
}

/**
 * Loads the plugin settings and exposes save and reset.
 *
 * Phases run loading → ready | error. save() and reset() resolve with the new
 * envelope and reject with the normalised restClient error, so the page decides
 * how to show a 422 versus anything else.
 *
 * @return {Object} `{ phase, values, locked, secrets, agent, error, save, reset, reload }`.
 */
export function useSettings() {
	const [ phase, setPhase ] = useState( SETTINGS_PHASES.LOADING );
	const [ data, setData ] = useState( EMPTY );
	const [ error, setError ] = useState( null );
	const [ attempt, setAttempt ] = useState( 0 );
	// Blocks every setState once the caller is gone: a request already in flight
	// would otherwise resolve into an unmounted hook.
	const unmountedRef = useRef( false );

	useEffect( () => {
		unmountedRef.current = false;
		return () => {
			unmountedRef.current = true;
		};
	}, [] );

	useEffect( () => {
		setPhase( SETTINGS_PHASES.LOADING );
		setError( null );
		restClient
			.get( 'settings' )
			.then( ( payload ) => {
				if ( unmountedRef.current ) {
					return;
				}
				setData( normalizeEnvelope( payload ) );
				setPhase( SETTINGS_PHASES.READY );
			} )
			.catch( ( err ) => {
				if ( unmountedRef.current ) {
					return;
				}
				setError( err );
				setPhase( SETTINGS_PHASES.ERROR );
			} );
	}, [ attempt ] );

	const adopt = useCallback( ( payload ) => {
		const next = normalizeEnvelope( payload );
		if ( ! unmountedRef.current ) {
			setData( next );
		}
		return next;
	}, [] );

	const save = useCallback(
		( patch ) => restClient.patch( 'settings', patch ).then( adopt ),
		[ adopt ]
	);

	const reset = useCallback(
		() => restClient.post( 'settings/reset' ).then( adopt ),
		[ adopt ]
	);

	const reload = useCallback( () => setAttempt( ( n ) => n + 1 ), [] );

	return {
		phase,
		values: data.values,
		locked: data.locked,
		secrets: data.secrets,
		agent: data.agent,
		error,
		save,
		reset,
		reload,
	};
}
