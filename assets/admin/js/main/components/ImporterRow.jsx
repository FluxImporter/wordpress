import { __ } from '@wordpress/i18n';
import {
	formatEntityType,
	formatSourceType,
	getStatusChipClasses,
} from '../../shared/formatters.js';

export function ImporterRow( { importer, onDelete } ) {
	const runHref = `admin.php?page=flux-importer-run&importer_id=${ encodeURIComponent(
		importer.id
	) }`;
	const editHref = `admin.php?page=flux-importer-edit&importer_id=${ encodeURIComponent(
		importer.id
	) }`;

	return (
		<tr className="border-b border-gray-200">
			<td className="px-4 py-3">
				<div className="font-medium text-gray-900">
					{ importer.name }
				</div>
				{ importer.description && (
					<div className="text-sm text-gray-500">
						{ importer.description }
					</div>
				) }
			</td>
			<td className="px-4 py-3">
				<Chip>{ formatSourceType( importer.source_type ) }</Chip>
			</td>
			<td className="px-4 py-3">
				<Chip>{ formatEntityType( importer.entity_type ) }</Chip>
			</td>
			<td className="px-4 py-3">
				<span
					className={ `inline-flex rounded px-2 py-1 text-xs font-medium ${ getStatusChipClasses(
						importer.status
					) }` }
				>
					{ importer.status }
				</span>
			</td>
			<td className="px-4 py-3 text-right">
				<a
					href={ runHref }
					className="mr-3 text-blue-600 hover:underline"
				>
					{ __( 'Run', 'flux-importer' ) }
				</a>
				<a
					href={ editHref }
					className="mr-3 text-blue-600 hover:underline"
				>
					{ __( 'Edit', 'flux-importer' ) }
				</a>
				<button
					type="button"
					onClick={ () => onDelete( importer ) }
					className="text-red-600 hover:underline"
				>
					{ __( 'Delete', 'flux-importer' ) }
				</button>
			</td>
		</tr>
	);
}

function Chip( { children } ) {
	return (
		<span className="inline-flex rounded bg-gray-100 px-2 py-1 text-xs font-medium text-gray-700">
			{ children }
		</span>
	);
}
