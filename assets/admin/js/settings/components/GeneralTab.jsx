import {
	Panel,
	PanelBody,
	PanelRow,
	TextControl,
	ToggleControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { FieldError } from './FieldError.jsx';

/**
 * General tab: chunk size and the reconciliation switch.
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.draft       Draft values nested by section.
 * @param {Object}   props.fieldErrors Dotted key => server error code.
 * @param {Function} props.onChange    `( section, name, value )`.
 */
export function GeneralTab( { draft, fieldErrors, onChange } ) {
	const chunkSize = draft?.general?.chunk_size;
	const reconcile = draft?.reconciliation?.enabled;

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
			<PanelBody
				title={ __( 'Reconciliation', 'flux-importer' ) }
				initialOpen
			>
				<PanelRow>
					<ToggleControl
						label={ __(
							'Reconcile removed records',
							'flux-importer'
						) }
						checked={ Boolean( reconcile ) }
						help={ __(
							'When on, posts that disappear from the source are marked Removed and restored when they reappear. Turn it off for partial feeds that do not carry every record.',
							'flux-importer'
						) }
						onChange={ ( value ) =>
							onChange( 'reconciliation', 'enabled', value )
						}
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'reconciliation.enabled' ] } />
			</PanelBody>
		</Panel>
	);
}
