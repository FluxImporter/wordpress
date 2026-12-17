import { CheckboxControl, Notice, PanelBody } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { FieldError } from './FieldError.jsx';

/**
 * Agent access (Task 19 fix round 1, Ruling 64): whether AI agents may use the import
 * tools as Abilities API abilities or over the plugin's REST route. Off until an administrator turns it on here; an
 * update that changes the tools turns it off again until they review the new ones.
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.draft       Draft values nested by section.
 * @param {Object}   [props.agent]     The server's `agent` view: `{ state, enabled,
 *                                     forced, available, tools }`.
 * @param {Object}   props.fieldErrors Dotted key => server error code.
 * @param {Function} props.onChange    `( section, name, value )`.
 */
export function AgentAccessPanel( { draft, agent, fieldErrors, onChange } ) {
	if ( ! agent ) {
		return null;
	}
	const checked = true === draft?.agent?.enabled;
	const forced = 'boolean' === typeof agent.forced;
	const tools = Array.isArray( agent.tools ) ? agent.tools : [];

	return (
		<PanelBody title={ __( 'AI agents', 'flux-importer' ) } initialOpen>
			<p className="description">
				{ __(
					'Let AI agents plan and run imports of content and terms through the WordPress Abilities API (for example with the MCP adapter) or its REST route (flux-importer/v1/agent). An agent always runs a dry run first and imports only after you agree. Its imports never remove entries, and you can roll them back from the Jobs tab. The agent tools never import, change or roll back users or roles.',
					'flux-importer'
				) }
			</p>
			{ 'tools_changed' === agent.state && ! checked ? (
				<Notice status="warning" isDismissible={ false }>
					{ __(
						'Agent access was turned off because an update changed the tools. Turn it on again to allow the tools as they are now.',
						'flux-importer'
					) }
				</Notice>
			) : null }
			{ agent.available ? null : (
				<p className="description">
					{ __(
						'This WordPress has no Abilities API (it arrived in WordPress 6.9), so here this setting covers only the REST route.',
						'flux-importer'
					) }
				</p>
			) }
			<p className="description">
				<strong>
					{ __(
						'Turning this on lets an outside AI tool act on this site with the permissions of the WordPress user whose application password or sign-in it uses.',
						'flux-importer'
					) }
				</strong>
			</p>
			<CheckboxControl
				label={ __(
					'Let AI agents use the import tools',
					'flux-importer'
				) }
				checked={ forced ? agent.forced : checked }
				disabled={ forced }
				help={
					forced
						? sprintf(
								/* translators: %s: the filter's name. */
								__(
									'Set on this site by the %s filter.',
									'flux-importer'
								),
								'flux-importer/agent/enabled'
						  )
						: __(
								'Only WP-CLI (wp flux-importer agent) works whatever this setting says, as it needs shell access to the site.',
								'flux-importer'
						  )
				}
				onChange={ ( on ) => onChange( 'agent', 'enabled', on ) }
			/>
			<FieldError code={ fieldErrors[ 'agent.enabled' ] } />
			{ ( forced ? agent.forced : checked ) && tools.length > 0 ? (
				<>
					<p className="description">
						{ __( 'Agents can use these tools:', 'flux-importer' ) }
					</p>
					<ul className="ul-disc">
						{ tools.map( ( tool ) => (
							<li key={ tool.name }>
								{ tool.label } <code>{ tool.ability }</code>
							</li>
						) ) }
					</ul>
				</>
			) : null }
		</PanelBody>
	);
}
