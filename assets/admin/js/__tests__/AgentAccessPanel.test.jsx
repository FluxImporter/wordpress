import { fireEvent, render, screen } from '@testing-library/react';
import { Panel } from '@wordpress/components';
import { AgentAccessPanel } from '../settings/components/AgentAccessPanel.jsx';
import { normalizeEnvelope } from '../settings/hooks/useSettings.js';

const TOOLS = [
	{
		name: 'list_templates',
		ability: 'flux-importer/list-templates',
		label: 'List import templates',
	},
	{
		name: 'dry_run',
		ability: 'flux-importer/dry-run',
		label: 'Plan an import (dry run)',
	},
];

function agent( fields = {} ) {
	return {
		state: 'off',
		enabled: false,
		forced: null,
		available: true,
		tools: TOOLS,
		...fields,
	};
}

function renderPanel( overrides = {} ) {
	const props = {
		draft: { agent: { enabled: false } },
		agent: agent(),
		fieldErrors: {},
		onChange: jest.fn(),
		...overrides,
	};
	render(
		<Panel>
			<AgentAccessPanel { ...props } />
		</Panel>
	);
	return props;
}

describe( 'AgentAccessPanel', () => {
	it( 'is off by default, covers the REST route, says only WP-CLI stays open, and lists no tools', () => {
		renderPanel();

		const box = screen.getByLabelText(
			'Let AI agents use the import tools'
		);
		expect( box ).not.toBeChecked();
		expect(
			screen.getByText(
				/Only WP-CLI \(wp flux-importer agent\) works whatever this setting says/
			)
		).toBeInTheDocument();
		expect(
			screen.getByText( /or its REST route \(flux-importer\/v1\/agent\)/ )
		).toBeInTheDocument();
		expect( screen.queryByText( 'flux-importer/dry-run' ) ).toBeNull();
	} );

	it( 'says, next to the switch, that it lets an outside AI tool act as a user, and never on users', () => {
		renderPanel();

		expect(
			screen.getByText(
				/lets an outside AI tool act on this site with the permissions of the WordPress user/
			)
		).toBeInTheDocument();
		expect(
			screen.getByText(
				/never import, change or roll back users or roles/
			)
		).toBeInTheDocument();
	} );

	it( 'reports the change and lists the tools once it is on', () => {
		const { onChange } = renderPanel();
		fireEvent.click(
			screen.getByLabelText( 'Let AI agents use the import tools' )
		);
		expect( onChange ).toHaveBeenCalledWith( 'agent', 'enabled', true );

		renderPanel( { draft: { agent: { enabled: true } } } );
		expect(
			screen.getByText( 'flux-importer/dry-run' )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Plan an import (dry run)', { exact: false } )
		).toBeInTheDocument();
	} );

	it( 'says why access is off after the tools changed', () => {
		renderPanel( { agent: agent( { state: 'tools_changed' } ) } );

		// The notice and its spoken copy.
		expect(
			screen.getAllByText(
				/turned off because an update changed the tools/
			).length
		).toBeGreaterThan( 0 );
	} );

	it( 'shows what the filter sets and locks the box', () => {
		renderPanel( { agent: agent( { forced: true, enabled: true } ) } );

		const box = screen.getByLabelText(
			'Let AI agents use the import tools'
		);
		expect( box ).toBeChecked();
		expect( box ).toBeDisabled();
		expect(
			screen.getByText( /flux-importer\/agent\/enabled filter/ )
		).toBeInTheDocument();
	} );

	it( 'says when WordPress has no Abilities API', () => {
		renderPanel( { agent: agent( { available: false } ) } );

		expect( screen.getByText( /no Abilities API/ ) ).toBeInTheDocument();
	} );

	it( 'renders nothing without the server view', () => {
		const { container } = render(
			<AgentAccessPanel
				draft={ {} }
				agent={ null }
				fieldErrors={ {} }
				onChange={ jest.fn() }
			/>
		);
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'keeps the agent view from the envelope', () => {
		expect( normalizeEnvelope( { agent: agent() } ).agent.state ).toBe(
			'off'
		);
		expect( normalizeEnvelope( {} ).agent ).toBeNull();
	} );
} );
