import { useCallback, useEffect, useState } from '@wordpress/element';

const LOADING = { status: 'loading', items: [], error: null };

/**
 * One list's state: `loading`, then `ready` with its items, `forbidden` on a 403, or
 * `failed` with the error. `retry()` reads it again.
 *
 * @param {Function} fetchList Reads the list; a stable, module-level function.
 * @return {{status: string, items: Object[], error: ?Object, retry: Function}} The state.
 */
export function useList( fetchList ) {
	const [ state, setState ] = useState( LOADING );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		let live = true;
		setState( LOADING );
		fetchList().then(
			( items ) => {
				if ( live ) {
					setState( { status: 'ready', items, error: null } );
				}
			},
			( error ) => {
				if ( live ) {
					const forbidden = 403 === Number( error?.data?.status );
					setState( {
						status: forbidden ? 'forbidden' : 'failed',
						items: [],
						error,
					} );
				}
			}
		);
		return () => {
			live = false;
		};
	}, [ fetchList, attempt ] );

	const retry = useCallback( () => setAttempt( ( n ) => n + 1 ), [] );

	return { ...state, retry };
}
