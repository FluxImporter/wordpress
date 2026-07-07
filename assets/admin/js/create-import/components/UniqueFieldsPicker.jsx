import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export function UniqueFieldsPicker( { value, onChange, fields } ) {
	const groupId = useId();
	const selected = Array.isArray( value ) ? value : [];
	const hasFields = Array.isArray( fields ) && fields.length > 0;

	const toggle = ( field ) => {
		if ( selected.includes( field ) ) {
			onChange( selected.filter( ( f ) => f !== field ) );
			return;
		}
		onChange( [ ...selected, field ] );
	};

	return (
		<div className="mt-4">
			<span
				id={ groupId }
				className="mb-1 block text-sm font-medium text-gray-700"
			>
				{ __( 'Unique fields', 'flux-importer' ) }
			</span>
			<p className="mb-2 text-xs text-gray-500">
				{ __(
					'Pick the source field(s) that uniquely identify a record. Required for updates on re-import.',
					'flux-importer'
				) }
			</p>
			{ hasFields ? (
				<ul
					aria-labelledby={ groupId }
					className="flex flex-wrap gap-x-4 gap-y-2"
				>
					{ fields.map( ( field ) => {
						const inputId = `${ groupId }-${ field }`;
						return (
							<li
								key={ field }
								className="flex items-center gap-1"
							>
								<input
									id={ inputId }
									type="checkbox"
									checked={ selected.includes( field ) }
									onChange={ () => toggle( field ) }
								/>
								<label
									htmlFor={ inputId }
									className="text-sm text-gray-700"
								>
									{ field }
								</label>
							</li>
						);
					} ) }
				</ul>
			) : (
				<p className="text-xs text-gray-400">
					{ __(
						'No source fields discovered yet.',
						'flux-importer'
					) }
				</p>
			) }
		</div>
	);
}
