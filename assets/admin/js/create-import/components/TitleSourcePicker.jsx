import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { SourceFieldPicker } from './SourceFieldPicker.jsx';

export function TitleSourcePicker( { value, onChange, fields } ) {
	const id = useId();
	return (
		<div className="mt-4">
			<label
				htmlFor={ id }
				className="mb-1 block text-sm font-medium text-gray-700"
			>
				{ __( 'Title source', 'flux-importer' ) }
			</label>
			<SourceFieldPicker
				id={ id }
				value={ value ?? '' }
				onChange={ onChange }
				fields={ fields }
			/>
			<p className="mt-1 text-xs text-gray-500">
				{ __(
					'Fallback source field used when no explicit post_title mapping is set.',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
