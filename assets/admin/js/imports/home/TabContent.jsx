import { LoadFailed, LoadingRows } from '../ui/states.jsx';

/**
 * The one line each tab opens with: what is here, lead in bold ("23 imports"), then the
 * rest ("1 running · 1 failed"). Empty parts are dropped.
 *
 * @param {Object}   props
 * @param {string}   props.lead The count, in words.
 * @param {string[]} props.rest More about it.
 * @return {JSX.Element} The line.
 */
export function TabSummary( { lead, rest = [] } ) {
	const parts = rest.filter( ( s ) => '' !== s );
	return (
		<p className="flux-imports-summary">
			<strong>{ lead }</strong>
			{ parts.map( ( s ) => ` · ${ s }` ).join( '' ) }
		</p>
	);
}

/**
 * A tab's body for one list: loading, failed, empty, or the summary line and whatever the
 * tab's slice draws under it (`children`).
 *
 * @param {Object}      props
 * @param {Object}      props.list         The list's state, from `useList`.
 * @param {string}      props.loadingLabel What loads ("Loading the imports").
 * @param {string}      props.failedTitle  What failed ("Imports could not be loaded.").
 * @param {JSX.Element} props.empty        The empty state.
 * @param {JSX.Element} props.summary      The summary line, once there are rows.
 * @param {JSX.Element} props.children     The rows, drawn by the tab's slice.
 * @return {JSX.Element} The body.
 */
export function TabContent( {
	list,
	loadingLabel,
	failedTitle,
	empty,
	summary,
	children = null,
} ) {
	if ( 'loading' === list.status ) {
		return <LoadingRows label={ loadingLabel } />;
	}
	if ( 'ready' !== list.status ) {
		return (
			<LoadFailed
				title={ failedTitle }
				error={ list.error }
				onRetry={ list.retry }
			/>
		);
	}
	if ( 0 === list.items.length ) {
		return empty;
	}
	return (
		<>
			{ summary }
			{ children }
		</>
	);
}
