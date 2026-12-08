import {
	CheckboxControl,
	Panel,
	PanelBody,
	PanelRow,
	TextControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { FieldError } from './FieldError.jsx';

/**
 * General tab: the chunk size, and the post types whose lists show a "Last import" column
 * (WordPress Task 31).
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.draft       Draft values nested by section.
 * @param {Object[]} props.postTypes   `{ name, label }` of each post type a list can show the column for.
 * @param {Object}   props.fieldErrors Dotted key => server error code.
 * @param {Function} props.onChange    `( section, name, value )`.
 */
export function GeneralTab( { draft, postTypes = [], fieldErrors, onChange } ) {
	const chunkSize = draft?.general?.chunk_size;
	const columns = draft?.general?.last_import_columns ?? [];
	const toggle = ( name, on ) =>
		onChange(
			'general',
			'last_import_columns',
			on
				? [ ...columns.filter( ( c ) => c !== name ), name ]
				: columns.filter( ( c ) => c !== name )
		);

	return (
		<Panel>
			<PanelBody
				title={ __( 'Import runs', 'flux-importer' ) }
				initialOpen
			>
				<PanelRow>
					<TextControl
						label={ __( 'Chunk size', 'flux-importer' ) }
						type="number"
						min={ 1 }
						max={ 1000 }
						value={
							undefined === chunkSize ? '' : String( chunkSize )
						}
						help={ __(
							'Records processed per request. Lower it if runs pause for time or memory.',
							'flux-importer'
						) }
						onChange={ ( value ) =>
							onChange( 'general', 'chunk_size', value )
						}
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'general.chunk_size' ] } />
			</PanelBody>
			{ postTypes.length > 0 ? (
				<PanelBody
					title={ __( 'Post lists', 'flux-importer' ) }
					initialOpen
				>
					<fieldset className="flux-importer-settings__columns">
						<legend>
							{ __(
								'Show a Last import column',
								'flux-importer'
							) }
						</legend>
						<p className="description">
							{ __(
								'When the import last wrote each post, and what it did. Posts also show their import on their edit screen.',
								'flux-importer'
							) }
						</p>
						{ postTypes.map( ( type ) => (
							<CheckboxControl
								key={ type.name }
								label={ type.label }
								checked={ columns.includes( type.name ) }
								onChange={ ( on ) => toggle( type.name, on ) }
							/>
						) ) }
					</fieldset>
					<FieldError
						code={ fieldErrors[ 'general.last_import_columns' ] }
					/>
				</PanelBody>
			) : null }
		</Panel>
	);
}
