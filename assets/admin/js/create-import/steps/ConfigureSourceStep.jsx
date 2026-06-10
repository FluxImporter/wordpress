import { __ } from '@wordpress/i18n';
import { ApiSourceConfig } from '../components/ApiSourceConfig.jsx';
import { FileSourceConfig } from '../components/FileSourceConfig.jsx';

export function ConfigureSourceStep( { sourceConfig, updateSourceConfig } ) {
	const type = sourceConfig?.type ?? '';

	if ( ! type ) {
		return (
			<div>
				<h2 className="mb-2 text-lg font-semibold">
					{ __( 'Configure source', 'flux-importer' ) }
				</h2>
				<p className="text-gray-600">
					{ __(
						'Pick a source type in Step 1 first.',
						'flux-importer'
					) }
				</p>
			</div>
		);
	}

	if ( type === 'api' ) {
		return (
			<ApiSourceConfig
				sourceConfig={ sourceConfig }
				updateSourceConfig={ updateSourceConfig }
			/>
		);
	}

	if ( type === 'file' ) {
		return (
			<FileSourceConfig
				sourceConfig={ sourceConfig }
				updateSourceConfig={ updateSourceConfig }
			/>
		);
	}

	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Configure source', 'flux-importer' ) }
			</h2>
			<p className="text-gray-600">
				{ __(
					'Coming soon — choose API or File for now.',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
