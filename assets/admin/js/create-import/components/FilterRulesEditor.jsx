import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { FilterRuleRow } from './FilterRuleRow.jsx';

const DEFAULT_RULE = { field: '', operator: 'equals', value: '' };

export function FilterRulesEditor( { value, onChange, logic, onLogicChange } ) {
	const logicId = useId();
	const rules = Array.isArray( value ) ? value : [];

	const patchRow = ( index, nextRule ) => {
		onChange(
			rules.map( ( rule, i ) => ( i === index ? nextRule : rule ) )
		);
	};

	const removeRow = ( index ) => {
		onChange( rules.filter( ( _, i ) => i !== index ) );
	};

	const addRow = () => {
		onChange( [ ...rules, DEFAULT_RULE ] );
	};

	return (
		<div className="mt-4">
			<div className="mb-3">
				<label
					htmlFor={ logicId }
					className="mb-1 block text-sm font-medium text-gray-700"
				>
					{ __( 'Match logic', 'flux-importer' ) }
				</label>
				<select
					id={ logicId }
					value={ logic }
					onChange={ ( e ) => onLogicChange( e.target.value ) }
					className="block rounded border border-gray-300 px-3 py-2"
				>
					<option value="AND">
						{ __( 'AND — every rule must match', 'flux-importer' ) }
					</option>
					<option value="OR">
						{ __( 'OR — any rule must match', 'flux-importer' ) }
					</option>
				</select>
			</div>

			<ul className="space-y-3">
				{ rules.map( ( rule, index ) => (
					<FilterRuleRow
						key={ index }
						value={ rule }
						onChange={ ( nextRule ) => patchRow( index, nextRule ) }
						onRemove={ () => removeRow( index ) }
					/>
				) ) }
			</ul>

			<button
				type="button"
				onClick={ addRow }
				className="mt-3 rounded border border-gray-300 px-3 py-2 text-sm hover:bg-gray-50"
			>
				{ __( 'Add rule', 'flux-importer' ) }
			</button>
		</div>
	);
}
