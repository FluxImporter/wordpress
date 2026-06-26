import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

function getOperators() {
	return [
		{ id: 'equals', label: __( 'equals', 'flux-importer' ) },
		{ id: 'not_equals', label: __( 'not equals', 'flux-importer' ) },
		{ id: 'contains', label: __( 'contains', 'flux-importer' ) },
		{ id: 'not_contains', label: __( 'not contains', 'flux-importer' ) },
		{ id: 'starts_with', label: __( 'starts with', 'flux-importer' ) },
		{ id: 'ends_with', label: __( 'ends with', 'flux-importer' ) },
		{ id: 'greater_than', label: __( 'greater than', 'flux-importer' ) },
		{ id: 'less_than', label: __( 'less than', 'flux-importer' ) },
		{
			id: 'greater_or_equal',
			label: __( 'greater or equal', 'flux-importer' ),
		},
		{ id: 'less_or_equal', label: __( 'less or equal', 'flux-importer' ) },
		{ id: 'is_empty', label: __( 'is empty', 'flux-importer' ) },
		{ id: 'is_not_empty', label: __( 'is not empty', 'flux-importer' ) },
		{
			id: 'in_list',
			label: __( 'in list (comma-separated)', 'flux-importer' ),
		},
		{
			id: 'not_in_list',
			label: __( 'not in list (comma-separated)', 'flux-importer' ),
		},
		{ id: 'regex', label: __( 'matches regex', 'flux-importer' ) },
	];
}

const VALUELESS = new Set( [ 'is_empty', 'is_not_empty' ] );

export function FilterRuleRow( { value, onChange, onRemove } ) {
	const fieldId = useId();
	const operatorId = useId();
	const valueId = useId();

	const operators = getOperators();
	const valueless = VALUELESS.has( value.operator );

	return (
		<li className="flex items-end gap-2">
			<div className="flex-1">
				<label
					htmlFor={ fieldId }
					className="mb-1 block text-xs font-medium text-gray-700"
				>
					{ __( 'Field', 'flux-importer' ) }
				</label>
				<input
					id={ fieldId }
					type="text"
					value={ value.field }
					onChange={ ( e ) =>
						onChange( { ...value, field: e.target.value } )
					}
					placeholder={ __( 'e.g. status', 'flux-importer' ) }
					className="block w-full rounded border border-gray-300 px-3 py-2"
				/>
			</div>

			<div className="flex-1">
				<label
					htmlFor={ operatorId }
					className="mb-1 block text-xs font-medium text-gray-700"
				>
					{ __( 'Operator', 'flux-importer' ) }
				</label>
				<select
					id={ operatorId }
					value={ value.operator }
					onChange={ ( e ) =>
						onChange( { ...value, operator: e.target.value } )
					}
					className="block w-full rounded border border-gray-300 px-3 py-2"
				>
					{ operators.map( ( op ) => (
						<option key={ op.id } value={ op.id }>
							{ op.label }
						</option>
					) ) }
				</select>
			</div>

			{ ! valueless && (
				<div className="flex-1">
					<label
						htmlFor={ valueId }
						className="mb-1 block text-xs font-medium text-gray-700"
					>
						{ __( 'Value', 'flux-importer' ) }
					</label>
					<input
						id={ valueId }
						type="text"
						value={ value.value }
						onChange={ ( e ) =>
							onChange( { ...value, value: e.target.value } )
						}
						className="block w-full rounded border border-gray-300 px-3 py-2"
					/>
				</div>
			) }

			<button
				type="button"
				onClick={ onRemove }
				className="rounded border border-red-300 px-3 py-2 text-sm text-red-700 hover:bg-red-50"
			>
				{ __( 'Remove rule', 'flux-importer' ) }
			</button>
		</li>
	);
}
