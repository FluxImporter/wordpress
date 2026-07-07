import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export function ContentTemplateEditor( { value, onChange, fields } ) {
	const id = useId();
	const hasFields = Array.isArray( fields ) && fields.length > 0;

	return (
		<div className="mt-4">
			<label
				htmlFor={ id }
				className="mb-1 block text-sm font-medium text-gray-700"
			>
				{ __( 'Content template', 'flux-importer' ) }
			</label>
			<textarea
				id={ id }
				value={ value ?? '' }
				onChange={ ( e ) => onChange( e.target.value ) }
				rows={ 4 }
				className="block w-full rounded border border-gray-300 px-3 py-2 font-mono text-sm"
				placeholder={ __(
					'e.g. By {{author.name}} on {{date}}',
					'flux-importer'
				) }
			/>
			<p className="mt-1 text-xs text-gray-500">
				{ __(
					'Use double-brace placeholders to inject source values.',
					'flux-importer'
				) }
			</p>
			{ hasFields ? (
				<ul className="mt-1 flex flex-wrap gap-x-2 text-xs text-gray-500">
					{ fields.map( ( field ) => (
						<li key={ field }>
							<code>{ `{{${ field }}}` }</code>
						</li>
					) ) }
				</ul>
			) : (
				<p className="mt-1 text-xs text-gray-400">
					{ __(
						'No source fields discovered yet.',
						'flux-importer'
					) }
				</p>
			) }
		</div>
	);
}
