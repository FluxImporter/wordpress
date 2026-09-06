import { __, sprintf } from '@wordpress/i18n';
import { getStatusChipClasses } from '../../shared/formatters.js';
import { useImporters } from '../../shared/useImporters.js';

/**
 * Shown when the page loads without an importer_id — straight from the admin menu.
 *
 * Selecting navigates to the same deep link the importer list already uses, so the picked and
 * deep-linked paths converge. Drafts are listed too; choosing one lands on the publish gate.
 */
export function ImporterPicker() {
	const { importers, isLoading, error } = useImporters();

	if ( isLoading ) {
		return <p>{ __( 'Loading importers…', 'flux-importer' ) }</p>;
	}

	if ( error ) {
		return (
			<div
				role="alert"
				className="rounded border border-red-200 bg-red-50 p-4 text-red-700"
			>
				<p>
					{ sprintf(
						/* translators: %s: error message from the server. */
						__( 'Could not load importers: %s', 'flux-importer' ),
						error.message
					) }
				</p>
			</div>
		);
	}

	if ( 0 === importers.length ) {
		return (
			<div className="rounded-lg border border-gray-200 bg-gray-50 p-12 text-center">
				<p className="text-gray-600">
					{ __(
						'There are no importers to run yet.',
						'flux-importer'
					) }
				</p>
				<a
					href="admin.php?page=flux-importer-create"
					className="mt-4 inline-block rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700"
				>
					{ __( 'Create an importer', 'flux-importer' ) }
				</a>
			</div>
		);
	}

	return (
		<div className="rounded-lg border border-gray-200 bg-gray-50 p-5">
			<h2 className="text-lg font-semibold">
				{ __( 'Choose an importer to run', 'flux-importer' ) }
			</h2>
			<ul className="mt-4 flex flex-col gap-2">
				{ importers.map( ( importer ) => (
					<li
						key={ importer.id }
						className="flex items-center justify-between rounded border border-gray-200 bg-white px-4 py-3"
					>
						<a
							href={ `admin.php?page=flux-importer-run&importer_id=${ encodeURIComponent(
								importer.id
							) }` }
							className="font-medium text-blue-600 hover:underline"
						>
							{ importer.name ||
								__( 'Untitled importer', 'flux-importer' ) }
						</a>
						<span
							className={ `inline-flex rounded px-2 py-1 text-xs font-medium ${ getStatusChipClasses(
								importer.status
							) }` }
						>
							{ importer.status }
						</span>
					</li>
				) ) }
			</ul>
		</div>
	);
}
