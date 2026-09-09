import { __, sprintf } from '@wordpress/i18n';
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

	// Only reachable for a type added through the flux_importer_import_sources
	// filter, or stored on an importer created before that type was removed.
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Configure source', 'flux-importer' ) }
			</h2>
			<p className="text-gray-600">
				{ sprintf(
					// translators: %s: the stored source type, e.g. "database".
					__(
						'The "%s" source type has no configuration screen.',
						'flux-importer'
					),
					type
				) }
			</p>
			<p className="mt-2 text-gray-600">
				{ __(
					'Choose API or File in Step 1, or ask whoever registered this source type to supply its configuration component.',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
