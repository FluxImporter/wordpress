import { useCallback, useState } from '@wordpress/element';

export const TABS = [ 'jobs', 'templates', 'sources', 'schedules' ];

/**
 * The tab named by `?tab=`; an absent or unknown one is Jobs.
 *
 * @param {string} search A query string, `window.location.search`.
 * @return {string} A tab id.
 */
export function readTab( search ) {
	const tab = new URLSearchParams( search ).get( 'tab' );
	return TABS.includes( tab ) ? tab : 'jobs';
}

/**
 * Sets `?tab=`, keeping the other parameters (`page` above all). The URL is replaced, not
 * pushed, so Back leaves the page rather than walking the tabs.
 *
 * @param {string} tab A tab id.
 */
export function writeTab( tab ) {
	const url = new URL( window.location.href );
	url.searchParams.set( 'tab', tab );
	window.history.replaceState( window.history.state, '', url.href );
}

/**
 * The open tab, kept in `?tab=` so a reload or a shared link opens the same one.
 *
 * @return {[string, Function]} The tab and a setter that also writes the URL.
 */
export function useTab() {
	const [ tab, setTab ] = useState( () => readTab( window.location.search ) );
	const goTo = useCallback( ( next ) => {
		const id = TABS.includes( next ) ? next : 'jobs';
		writeTab( id );
		setTab( id );
	}, [] );
	return [ tab, goTo ];
}
