import { Button, Panel, PanelBody, PanelRow } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { AgentAccessPanel } from './AgentAccessPanel.jsx';

/**
 * Advanced tab: AI agent access and the reset section.
 *
 * The settings keep `queue.redis_*` (host, port, password) for clean-up only: nothing queues imports in Redis, so the
 * tab doesn't offer them, and Reset and uninstall still remove a password saved before (Task 24 fix round 1).
 *
 * @param {Object}   props                 Props.
 * @param {Object}   props.draft           Draft values nested by section.
 * @param {Object}   [props.agent]         The server's agent access view.
 * @param {Object}   props.fieldErrors     Dotted key => server error code.
 * @param {Function} props.onChange        `( section, name, value )`.
 * @param {Function} props.onResetRequest  Called when the user asks to reset.
 * @param {boolean}  [props.resetDisabled] Disables the reset button, for while a
 *                                         request is already in flight.
 */
export function AdvancedTab( {
	draft,
	agent,
	fieldErrors,
	onChange,
	onResetRequest,
	resetDisabled = false,
} ) {
	return (
		<Panel>
			<AgentAccessPanel
				draft={ draft }
				agent={ agent }
				fieldErrors={ fieldErrors }
				onChange={ onChange }
			/>
			<PanelBody title={ __( 'Reset', 'flux-importer' ) } initialOpen>
				<p className="description">
					{ __(
						'Restore every setting to its default. A saved AI API key is removed.',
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
