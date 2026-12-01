import { Panel, PanelBody, PanelRow, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { FieldError } from './FieldError.jsx';

/**
 * General tab: the chunk size.
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.draft       Draft values nested by section.
 * @param {Object}   props.fieldErrors Dotted key => server error code.
 * @param {Function} props.onChange    `( section, name, value )`.
 */
export function GeneralTab( { draft, fieldErrors, onChange } ) {
	const chunkSize = draft?.general?.chunk_size;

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
		</Panel>
	);
}
