import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SourceFieldPicker } from './SourceFieldPicker.jsx';
import { DestinationFieldPicker } from './DestinationFieldPicker.jsx';

export function MappingRuleRow( {
	rule,
	fields,
	transforms,
	entityType,
	postType,
	onChange,
	onRemove,
} ) {
	const sourceId = useId();
	const transformId = useId();

	return (
		<li className="flex flex-col gap-2 rounded border border-gray-200 p-3 sm:flex-row sm:items-end">
			<div className="flex-1">
				<label
					htmlFor={ sourceId }
					className="mb-1 block text-xs font-medium text-gray-700"
				>
					{ __( 'Source field', 'flux-importer' ) }
				</label>
				<SourceFieldPicker
					id={ sourceId }
					value={ rule.source }
					onChange={ ( next ) =>
						onChange( { ...rule, source: next } )
					}
					fields={ fields }
				/>
			</div>

			<div aria-hidden="true" className="hidden text-gray-400 sm:block">
				→
			</div>

			<div className="flex-1">
				<DestinationFieldPicker
					value={ rule.destination }
					onChange={ ( next ) =>
						onChange( { ...rule, destination: next } )
					}
					entityType={ entityType }
					postType={ postType }
				/>
			</div>

			<div className="sm:w-40">
				<label
					htmlFor={ transformId }
					className="mb-1 block text-xs font-medium text-gray-700"
				>
					{ __( 'Transform', 'flux-importer' ) }
				</label>
				<select
					id={ transformId }
					value={ rule.transform }
					onChange={ ( e ) =>
						onChange( { ...rule, transform: e.target.value } )
					}
					className="block w-full rounded border border-gray-300 px-3 py-2"
				>
					<option value="">
						{ __( '— no transform —', 'flux-importer' ) }
					</option>
					{ ( transforms ?? [] ).map( ( t ) => (
						<option key={ t } value={ t }>
							{ t }
						</option>
					) ) }
				</select>
			</div>

			<button
				type="button"
				onClick={ onRemove }
				className="rounded border border-red-300 px-3 py-2 text-sm text-red-700 hover:bg-red-50"
			>
				{ __( 'Remove mapping', 'flux-importer' ) }
			</button>
		</li>
	);
}
