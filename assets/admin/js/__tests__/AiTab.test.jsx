import { fireEvent, render, screen } from '@testing-library/react';
import { AiTab } from '../settings/components/AiTab.jsx';

function renderTab( overrides = {} ) {
	const props = {
		draft: { ai: { instructions: '' } },
		ai: { available: true, reason: null, message: null },
		connectorsUrl: 'https://example.test/wp-admin/options-connectors.php',
		fieldErrors: {},
		onChange: jest.fn(),
		...overrides,
	};
	render( <AiTab { ...props } /> );
	return { props };
}

describe( 'AiTab', () => {
	it( 'keeps no provider, key or model of its own', () => {
		renderTab();
		expect( screen.queryByLabelText( 'Provider' ) ).not.toBeInTheDocument();
		expect( screen.queryByLabelText( 'API key' ) ).not.toBeInTheDocument();
		expect( screen.queryByLabelText( 'Model' ) ).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Test connection' } )
		).not.toBeInTheDocument();
		expect(
			screen.getByText( /sample records from your source are sent/i )
		).toBeInTheDocument();
	} );

	it( 'says when WordPress has a provider connected', () => {
		renderTab();
		expect(
			screen.getAllByText(
				/An AI provider is connected to WordPress/
			)[ 0 ]
		).toBeInTheDocument();
		expect( screen.getByLabelText( 'Instructions' ) ).toBeInTheDocument();
	} );

	it( 'points to Connectors when no provider is connected', () => {
		renderTab( {
			ai: {
				available: false,
				reason: 'no_provider',
				message:
					'Connect an AI provider under Settings → Connectors to use AI suggestions.',
			},
		} );
		expect(
			screen.getAllByText( /Connect an AI provider under Settings/ )[ 0 ]
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: /Open Connectors/ } )
		).toHaveAttribute(
			'href',
			'https://example.test/wp-admin/options-connectors.php'
		);
	} );

	it( 'below WordPress 7.0 says AI is off and hides the instructions', () => {
		renderTab( {
			ai: {
				available: false,
				reason: 'unsupported',
				message: 'AI suggestions need WordPress 7.0 or later.',
			},
		} );
		expect(
			screen.getAllByText(
				'AI suggestions need WordPress 7.0 or later.'
			)[ 0 ]
		).toBeInTheDocument();
		expect(
			screen.queryByLabelText( 'Instructions' )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'link', { name: /Open Connectors/ } )
		).not.toBeInTheDocument();
	} );

	it( 'reports an instructions change with section and name', () => {
		const { props } = renderTab();
		fireEvent.change( screen.getByLabelText( 'Instructions' ), {
			target: { value: 'Prefer SKU.' },
		} );
		expect( props.onChange ).toHaveBeenCalledWith(
			'ai',
			'instructions',
			'Prefer SKU.'
		);
	} );
} );
