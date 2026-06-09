import { __ } from '@wordpress/i18n';
import { ImporterRow } from './ImporterRow.jsx';

export function ImporterTable( { importers, onDelete } ) {
	return (
		<table className="min-w-full border-collapse rounded-lg bg-white shadow-sm">
			<thead className="border-b border-gray-200 text-left text-sm text-gray-600">
				<tr>
					<th className="px-4 py-3 font-medium">
						{ __( 'Name', 'flux-importer' ) }
					</th>
					<th className="px-4 py-3 font-medium">
						{ __( 'Source', 'flux-importer' ) }
					</th>
					<th className="px-4 py-3 font-medium">
						{ __( 'Destination', 'flux-importer' ) }
					</th>
					<th className="px-4 py-3 font-medium">
						{ __( 'Status', 'flux-importer' ) }
					</th>
					<th className="px-4 py-3 font-medium text-right">
						{ __( 'Actions', 'flux-importer' ) }
					</th>
				</tr>
			</thead>
			<tbody>
				{ importers.map( ( importer ) => (
					<ImporterRow
						key={ importer.id }
						importer={ importer }
						onDelete={ onDelete }
					/>
				) ) }
			</tbody>
		</table>
	);
}
