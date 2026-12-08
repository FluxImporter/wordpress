import {
	Button,
	Panel,
	PanelBody,
	PanelRow,
	TextControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { AgentAccessPanel } from './AgentAccessPanel.jsx';
import { FieldError } from './FieldError.jsx';
import { SecretField } from './SecretField.jsx';

/**
 * Advanced tab: AI agent access, the Redis queue connection and the reset section.
 *
 * @param {Object}   props                 Props.
 * @param {Object}   props.draft           Draft values nested by section.
 * @param {Object}   [props.agent]         The server's agent access view.
 * @param {string[]} props.locked          Dotted keys defined by wp-config constants.
 * @param {Object}   props.secrets         Dotted secret key => whether a value is saved.
 * @param {Object}   props.fieldErrors     Dotted key => server error code.
 * @param {Function} props.onChange        `( section, name, value )`.
 * @param {Function} props.onResetRequest  Called when the user asks to reset.
 * @param {boolean}  [props.resetDisabled] Disables the reset button, for while a
 *                                         request is already in flight.
 */
export function AdvancedTab( {
	draft,
	agent,
	locked,
	secrets,
	fieldErrors,
	onChange,
	onResetRequest,
	resetDisabled = false,
} ) {
	const queue = draft?.queue || {};
	const isLocked = ( key ) => locked.includes( key );
	const lockedHelp = __( 'Defined in wp-config.php.', 'flux-importer' );
	const port = queue.redis_port;

	return (
		<Panel>
			<AgentAccessPanel
				draft={ draft }
				agent={ agent }
				fieldErrors={ fieldErrors }
				onChange={ onChange }
			/>
			<PanelBody
				title={ __( 'Redis queue', 'flux-importer' ) }
				initialOpen
			>
				<p className="description">
					{ __(
						'Optional. When a host is set and reachable, import chunks are queued in Redis instead of transients.',
						'flux-importer'
					) }
				</p>
				<PanelRow>
					<TextControl
						label={ __( 'Redis host', 'flux-importer' ) }
						value={ queue.redis_host ?? '' }
						disabled={ isLocked( 'queue.redis_host' ) }
						help={
							isLocked( 'queue.redis_host' )
								? lockedHelp
								: undefined
						}
						onChange={ ( value ) =>
							onChange( 'queue', 'redis_host', value )
						}
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'queue.redis_host' ] } />
				<PanelRow>
					<TextControl
						label={ __( 'Redis port', 'flux-importer' ) }
						type="number"
						min={ 1 }
						max={ 65535 }
						value={ undefined === port ? '' : String( port ) }
						disabled={ isLocked( 'queue.redis_port' ) }
						help={
							isLocked( 'queue.redis_port' )
								? lockedHelp
								: undefined
						}
						onChange={ ( value ) =>
							onChange( 'queue', 'redis_port', value )
						}
					/>
				</PanelRow>
				<FieldError code={ fieldErrors[ 'queue.redis_port' ] } />
				<SecretField
					label={ __( 'Redis password', 'flux-importer' ) }
					value={ queue.redis_password }
					isSet={ Boolean( secrets[ 'queue.redis_password' ] ) }
					disabled={ isLocked( 'queue.redis_password' ) }
					lockedHelp={ lockedHelp }
					onChange={ ( value ) =>
						onChange( 'queue', 'redis_password', value )
					}
				/>
				<FieldError code={ fieldErrors[ 'queue.redis_password' ] } />
			</PanelBody>
			<PanelBody title={ __( 'Reset', 'flux-importer' ) } initialOpen>
				<p className="description">
					{ __(
						'Restore every setting on this page to its default. Saved credentials (the Redis password and the AI API key) are removed.',
						'flux-importer'
					) }
				</p>
				<PanelRow>
					<Button
						variant="secondary"
						isDestructive
						disabled={ resetDisabled }
						onClick={ onResetRequest }
					>
						{ __( 'Reset to defaults', 'flux-importer' ) }
					</Button>
				</PanelRow>
			</PanelBody>
		</Panel>
	);
}
