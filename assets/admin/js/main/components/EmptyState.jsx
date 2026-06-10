import { __ } from '@wordpress/i18n';

export function EmptyState() {
	return (
		<section className="rounded-lg border border-gray-200 bg-gray-50 p-12 text-center">
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'No importers yet', 'flux-importer' ) }
			</h2>
			<p className="mb-4 text-gray-600">
				{ __(
					'Set up your first importer to bring data from APIs or files into WordPress.',
					'flux-importer'
				) }
			</p>
			<a
				href="admin.php?page=flux-importer-create"
				className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700"
			>
				{ __( 'Create your first importer', 'flux-importer' ) }
			</a>
		</section>
	);
}
