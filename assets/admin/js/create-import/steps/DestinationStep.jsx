import { __ } from '@wordpress/i18n';

export function DestinationStep() {
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Set destination', 'flux-importer' ) }
			</h2>
			<p className="text-gray-600">
				{ __(
					'Coming soon — pick post, user, or term as the destination type.',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
