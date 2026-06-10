import { __ } from '@wordpress/i18n';

export function HeadersEditor( { value, onChange } ) {
	const rows = Array.isArray( value ) ? value : [];

	const updateRow = ( index, patch ) => {
		const next = rows.map( ( row, i ) =>
			i === index ? { ...row, ...patch } : row
		);
		onChange( next );
	};

	const removeRow = ( index ) => {
		onChange( rows.filter( ( _, i ) => i !== index ) );
	};

	const addRow = () => {
		onChange( [ ...rows, { key: '', value: '' } ] );
	};

	return (
		<div className="mt-4">
			<div className="mb-1 text-sm font-medium text-gray-700">
				{ __( 'Headers', 'flux-importer' ) }
			</div>
			<ul className="space-y-2">
				{ rows.map( ( row, index ) => (
					<li key={ index } className="flex items-center gap-2">
						<input
							type="text"
							value={ row.key }
							onChange={ ( e ) =>
								updateRow( index, { key: e.target.value } )
							}
							placeholder={ __( 'Header name', 'flux-importer' ) }
							className="flex-1 rounded border border-gray-300 px-3 py-2"
							aria-label={ __( 'Header name', 'flux-importer' ) }
						/>
						<input
							type="text"
							value={ row.value }
							onChange={ ( e ) =>
								updateRow( index, { value: e.target.value } )
							}
							placeholder={ __(
								'Header value',
								'flux-importer'
							) }
							className="flex-1 rounded border border-gray-300 px-3 py-2"
							aria-label={ __( 'Header value', 'flux-importer' ) }
						/>
						<button
							type="button"
							onClick={ () => removeRow( index ) }
							className="rounded border border-red-300 px-3 py-2 text-red-700 hover:bg-red-50"
						>
							{ __( 'Remove header', 'flux-importer' ) }
						</button>
					</li>
				) ) }
			</ul>
			<button
				type="button"
				onClick={ addRow }
				className="mt-2 rounded border border-gray-300 px-3 py-2 text-sm hover:bg-gray-50"
			>
				{ __( 'Add header', 'flux-importer' ) }
			</button>
		</div>
	);
}
