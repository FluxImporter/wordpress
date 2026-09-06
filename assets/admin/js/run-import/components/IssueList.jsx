/**
 * Renders the run's error or warning strings.
 *
 * These are machine-ish reasons from the pipeline (title_required, identity_unresolved, …) with
 * no record index attached, so they are shown verbatim.
 *
 * @param {Object}   props       Props.
 * @param {string}   props.title Section heading, already translated by the caller.
 * @param {string[]} props.items Issue strings.
 * @param {string}   props.tone  'error' or 'warning'.
 */
export function IssueList( { title, items, tone } ) {
	if ( ! Array.isArray( items ) || 0 === items.length ) {
		return null;
	}

	const isError = 'error' === tone;
	const wrapper = isError
		? 'mt-6 rounded-lg border border-red-200 bg-red-50 p-4 text-red-700'
		: 'mt-6 rounded-lg border border-yellow-200 bg-yellow-50 p-4 text-yellow-700';

	return (
		<div className={ wrapper }>
			{ /* Composed in JSX rather than sprintf: the title arrives translated and a bare
			     format string would be an untranslated user-facing string. */ }
			<h3 className="text-sm font-medium">
				{ title } ({ items.length })
			</h3>
			<ul className="mt-2 list-inside list-disc text-sm">
				{ items.map( ( item, index ) => (
					// Reasons repeat freely, so the index has to take part in the key.
					<li key={ `${ index }-${ item }` }>{ item }</li>
				) ) }
			</ul>
		</div>
	);
}
