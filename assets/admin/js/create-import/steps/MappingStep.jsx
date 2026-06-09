import { __ } from '@wordpress/i18n';

export function MappingStep() {
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Map fields', 'flux-importer' ) }
			</h2>
			<p className="text-gray-600">
				{ __(
					'Coming soon — wire source fields to destination fields.',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
