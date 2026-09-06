import { __ } from '@wordpress/i18n';
import {
	formatEntityType,
	formatSourceType,
	getStatusChipClasses,
} from '../../shared/formatters.js';

/**
 * Identity strip for the importer being run.
 *
 * @param {Object} props          Props.
 * @param {Object} props.importer Importer row, or null while loading.
 */
export function RunHeader( { importer } ) {
	if ( ! importer ) {
		return null;
	}

	return (
		<header className="mb-6 border-b border-gray-200 pb-4">
			<h2 className="text-xl font-semibold">
				{ importer.name || __( 'Untitled importer', 'flux-importer' ) }
			</h2>
			<div className="mt-2 flex items-center gap-2">
				<Chip>{ formatSourceType( importer.source_type ) }</Chip>
				<Chip>{ formatEntityType( importer.entity_type ) }</Chip>
				<span
					className={ `inline-flex rounded px-2 py-1 text-xs font-medium ${ getStatusChipClasses(
						importer.status
					) }` }
				>
					{ importer.status }
				</span>
			</div>
		</header>
	);
}

function Chip( { children } ) {
	return (
		<span className="inline-flex rounded bg-gray-100 px-2 py-1 text-xs font-medium text-gray-700">
			{ children }
		</span>
	);
}
