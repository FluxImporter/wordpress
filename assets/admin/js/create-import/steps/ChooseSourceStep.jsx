import { __ } from '@wordpress/i18n';

export function ChooseSourceStep() {
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Choose data source', 'flux-importer' ) }
			</h2>
			<p className="text-gray-600">
				{ __(
					'Coming soon — pick where your records live (API, file, XML, CSV).',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
