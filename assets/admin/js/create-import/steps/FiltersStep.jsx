import { __ } from '@wordpress/i18n';

export function FiltersStep() {
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Filters', 'flux-importer' ) }
			</h2>
			<p className="text-gray-600">
				{ __(
					'Coming soon — narrow records before they reach the destination.',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
