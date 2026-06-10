import { __ } from '@wordpress/i18n';

export function ConfigureSourceStep() {
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Configure source', 'flux-importer' ) }
			</h2>
			<p className="text-gray-600">
				{ __(
					'Coming soon — test the connection or upload a file.',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
