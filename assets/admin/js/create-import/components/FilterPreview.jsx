import { __, sprintf } from '@wordpress/i18n';

export function FilterPreview( { total, filtered, isLoading, error, hasRun } ) {
	if ( error ) {
		return (
			<div
				role="alert"
				className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
			>
				{ error.message || __( 'Filtering failed.', 'flux-importer' ) }
			</div>
		);
	}

	if ( isLoading ) {
		return (
			<p className="mt-4 text-sm text-gray-600">
				{ __( 'Filtering sample…', 'flux-importer' ) }
			</p>
		);
	}

	if ( ! hasRun ) {
		return (
			<p className="mt-4 text-sm text-gray-500">
				{ __( 'Add a rule to see what passes.', 'flux-importer' ) }
			</p>
		);
	}

	const countLabel = sprintf(
		// translators: 1: number of records that pass, 2: total sample size.
		__( '%1$d of %2$d records pass', 'flux-importer' ),
		filtered.length,
		total
	);

	return (
		<div className="mt-4">
			<p className="text-sm font-medium text-gray-700">{ countLabel }</p>
			{ filtered.length > 0 && (
				<pre
					data-testid="filter-preview-json"
					className="mt-2 overflow-auto rounded border border-gray-200 bg-gray-50 p-3 text-xs"
				>
					{ JSON.stringify( filtered[ 0 ], null, 2 ) }
				</pre>
			) }
		</div>
	);
}
