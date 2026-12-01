import { useCallback, useEffect, useRef, useState } from '@wordpress/element';

const LOADING = { status: 'loading', items: [], total: 0, error: null };

/**
 * One list's state: `loading`, then `ready` with its items and its count (`total`),
 * `forbidden` on a 403, or `failed` with the error. `retry()` reads it again from `loading`;
 * `refresh()` reads it again keeping what is shown until the answer comes, so a table and the
 * control that has focus stay mounted, and keeps it when the read fails.
 *
 * @param {Function} fetchList Reads the list (`{ items, total }`); a stable, module-level function.
 * @return {{status: string, items: Object[], total: number, error: ?Object, retry: Function, refresh: Function}} The state.
 */
export function useList( fetchList ) {
	const [ state, setState ] = useState( LOADING );
	const [ attempt, setAttempt ] = useState( 0 );
	const quiet = useRef( false );

	useEffect( () => {
		let live = true;
		const keep = quiet.current;
		quiet.current = false;
		if ( ! keep ) {
			setState( LOADING );
		}
		fetchList().then(
			( { items, total } ) => {
				if ( live ) {
					setState( { status: 'ready', items, total, error: null } );
				}
			},
			( error ) => {
				if ( live && ! keep ) {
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
	const refresh = useCallback( () => {
		quiet.current = true;
		setAttempt( ( n ) => n + 1 );
	}, [] );

	return { ...state, retry, refresh };
}
