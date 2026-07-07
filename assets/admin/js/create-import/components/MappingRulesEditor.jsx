import { __ } from '@wordpress/i18n';
import { MappingRuleRow } from './MappingRuleRow.jsx';

const BLANK_RULE = { source: '', destination: '', transform: '' };

let idCounter = 0;
function newId() {
	idCounter += 1;
	return `r-${ Date.now() }-${ idCounter }`;
}

export function MappingRulesEditor( {
	rules,
	fields,
	transforms,
	entityType,
	postType,
	onChange,
} ) {
	const displayed =
		Array.isArray( rules ) && rules.length > 0
			? rules
			: [ { ...BLANK_RULE, id: 'r-blank' } ];

	const patchRow = ( index, next ) => {
		const nextList = displayed.map( ( rule, i ) =>
			i === index ? next : rule
		);
		onChange( nextList );
	};

	const removeRow = ( index ) => {
		onChange( displayed.filter( ( _, i ) => i !== index ) );
	};

	const addRow = () => {
		onChange( [
			...( Array.isArray( rules ) ? rules : [] ),
			{ ...BLANK_RULE, id: newId() },
		] );
	};

	return (
		<div className="mt-4">
			<ul className="space-y-3">
				{ displayed.map( ( rule, index ) => (
					<MappingRuleRow
						key={ rule.id }
						rule={ rule }
						fields={ fields }
						transforms={ transforms }
						entityType={ entityType }
						postType={ postType }
						onChange={ ( next ) => patchRow( index, next ) }
						onRemove={ () => removeRow( index ) }
					/>
				) ) }
			</ul>

			<button
				type="button"
				onClick={ addRow }
				className="mt-3 rounded border border-gray-300 px-3 py-2 text-sm hover:bg-gray-50"
			>
				{ __( 'Add mapping', 'flux-importer' ) }
			</button>
		</div>
	);
}
