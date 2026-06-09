import { __ } from '@wordpress/i18n';

export function PageHeader() {
	return (
		<header className="mb-6 flex items-center justify-between">
			<h1 className="text-2xl font-semibold">
				{ __( 'Flux Importer', 'flux-importer' ) }
			</h1>
			<a
				href="admin.php?page=flux-importer-create"
				className="rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700"
			>
				{ __( 'Create new importer', 'flux-importer' ) }
			</a>
		</header>
	);
}
