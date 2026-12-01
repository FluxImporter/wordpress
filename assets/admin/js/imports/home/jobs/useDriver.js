import { useCallback, useEffect, useRef, useState } from '@wordpress/element';
import { stepJob } from './api.js';

/**
 * Runs jobs from the page: `drive(id)` calls `jobs/{id}/run` one step after another until the
 * job has no more work, the page goes, or `stop(id)`. Each step's answer is kept in `latest`, so
 * a row shows its progress before the list is read again. A job left mid-way (the page closed)
 * keeps its cursor: Run picks it up again.
 *
 * @param {Function} onEnd Called when a drive ends, however it ends.
 * @return {{latest: Object, driving: number[], drive: Function, stop: Function}} The driver.
 */
export function useDriver( onEnd ) {
	const [ latest, setLatest ] = useState( {} );
	const [ driving, setDriving ] = useState( [] );
	const active = useRef( new Set() );
	const mounted = useRef( true );

	useEffect( () => {
		mounted.current = true;
		const running = active.current;
		return () => {
			mounted.current = false;
			running.clear();
		};
	}, [] );

	const drive = useCallback(
		async ( id ) => {
			if ( active.current.has( id ) ) {
				return null;
			}
			active.current.add( id );
			setDriving( ( ids ) => [ ...ids, id ] );
			let job = null;
			try {
				while ( active.current.has( id ) && mounted.current ) {
					job = await stepJob( id );
					if ( ! mounted.current ) {
						break;
					}
					const step = job;
					setLatest( ( all ) => ( { ...all, [ id ]: step } ) );
					if ( ! step.more ) {
						break;
					}
				}
				return job;
			} finally {
				active.current.delete( id );
				if ( mounted.current ) {
					setDriving( ( ids ) => ids.filter( ( i ) => i !== id ) );
					onEnd();
				}
			}
		},
		[ onEnd ]
	);

	const stop = useCallback( ( id ) => {
		active.current.delete( id );
	}, [] );

	return { latest, driving, drive, stop };
}
