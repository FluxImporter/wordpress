import { CheckboxControl, Panel, PanelBody } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { FieldError } from './FieldError.jsx';

/**
 * General tab: the post types whose lists show a "Last import" column (WordPress Task 31).
 *
 * It offers no chunk size (Task 24d): a job's steps are bounded by time, so nothing read
 * `general.chunk_size`. The key stays in the settings schema, for Reset and uninstall only.
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.draft       Draft values nested by section.
 * @param {Object[]} props.postTypes   `{ name, label }` of each post type a list can show the column for.
 * @param {Object}   props.fieldErrors Dotted key => server error code.
 * @param {Function} props.onChange    `( section, name, value )`.
 */
export function GeneralTab( { draft, postTypes = [], fieldErrors, onChange } ) {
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
				title={ __( 'Post lists', 'flux-importer' ) }
				initialOpen
			>
				{ postTypes.length > 0 ? (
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
				) : (
					<p className="description">
						{ __(
							'No post type has a list that can show a Last import column.',
							'flux-importer'
						) }
					</p>
				) }
				<FieldError
					code={ fieldErrors[ 'general.last_import_columns' ] }
				/>
			</PanelBody>
		</Panel>
	);
}
