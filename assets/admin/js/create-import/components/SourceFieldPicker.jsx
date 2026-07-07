import { __ } from '@wordpress/i18n';

export function SourceFieldPicker( {
	value,
	onChange,
	fields,
	disabled,
	id,
	placeholder,
} ) {
	const empty = ! Array.isArray( fields ) || fields.length === 0;
	const placeholderLabel =
		placeholder ?? __( '— select a source field —', 'flux-importer' );

	return (
		<select
			id={ id }
			value={ value }
			onChange={ ( e ) => onChange( e.target.value ) }
			disabled={ disabled || empty }
			className="block w-full rounded border border-gray-300 px-3 py-2"
		>
			<option value="">{ placeholderLabel }</option>
			{ ( fields ?? [] ).map( ( field ) => (
				<option key={ field } value={ field }>
					{ field }
				</option>
			) ) }
		</select>
	);
}
