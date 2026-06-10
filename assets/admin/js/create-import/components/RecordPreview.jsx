import { __, sprintf } from '@wordpress/i18n';

export function RecordPreview( { records, isLoading, error, hasRun } ) {
	if ( error ) {
		return (
			<div
				role="alert"
				className="mt-4 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
			>
				{ error.message || __( 'Request failed.', 'flux-importer' ) }
			</div>
		);
	}

	if ( isLoading ) {
		return (
			<p className="mt-4 text-sm text-gray-600">
				{ __( 'Fetching sample…', 'flux-importer' ) }
			</p>
		);
	}

	if ( ! hasRun ) {
		return (
			<p className="mt-4 text-sm text-gray-500">
				{ __( 'Click to fetch a sample.', 'flux-importer' ) }
			</p>
		);
	}

	const count = records.length;
	const countLabel = sprintf(
		// translators: %d: number of records returned by the preview endpoint.
		__( 'Found %d records', 'flux-importer' ),
		count
	);

	return (
		<div className="mt-4">
			<p className="text-sm font-medium text-gray-700">{ countLabel }</p>
			{ count > 0 && (
				<pre
					data-testid="record-preview-json"
					className="mt-2 overflow-auto rounded border border-gray-200 bg-gray-50 p-3 text-xs"
				>
					{ JSON.stringify( records[ 0 ], null, 2 ) }
				</pre>
			) }
		</div>
	);
}
