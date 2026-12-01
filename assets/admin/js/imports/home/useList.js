import { useCallback, useEffect, useState } from '@wordpress/element';

const LOADING = { status: 'loading', items: [], total: 0, error: null };

/**
 * One list's state: `loading`, then `ready` with its items and its count (`total`),
 * `forbidden` on a 403, or `failed` with the error. `retry()` reads it again.
 *
 * @param {Function} fetchList Reads the list (`{ items, total }`); a stable, module-level function.
 * @return {{status: string, items: Object[], total: number, error: ?Object, retry: Function}} The state.
 */
export function useList( fetchList ) {
	const [ state, setState ] = useState( LOADING );
	const [ attempt, setAttempt ] = useState( 0 );

	useEffect( () => {
		let live = true;
		setState( LOADING );
		fetchList().then(
			( { items, total } ) => {
				if ( live ) {
					setState( { status: 'ready', items, total, error: null } );
				}
			},
			( error ) => {
				if ( live ) {
					const forbidden = 403 === Number( error?.data?.status );
					setState( {
						status: forbidden ? 'forbidden' : 'failed',
						items: [],
						total: 0,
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
