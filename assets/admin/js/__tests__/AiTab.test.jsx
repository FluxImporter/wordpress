jest.mock( '../shared/useAiProviders.js', () => ( {
	__esModule: true,
	useAiProviders: jest.fn(),
} ) );
jest.mock( '../shared/useTestAiConnection.js', () => ( {
	__esModule: true,
	useTestAiConnection: jest.fn(),
} ) );

import { fireEvent, render, screen } from '@testing-library/react';
import { AiTab } from '../settings/components/AiTab.jsx';
import { useAiProviders } from '../shared/useAiProviders.js';
import { useTestAiConnection } from '../shared/useTestAiConnection.js';

const PROVIDERS = [
	{
		id: 'openai',
		label: 'OpenAI',
		default_model: 'gpt-4o-mini',
		models: [ 'gpt-4o-mini', 'gpt-4o' ],
	},
	{
		id: 'anthropic',
		label: 'Anthropic',
		default_model: 'claude-haiku-4-5-20251001',
		models: [ 'claude-haiku-4-5-20251001' ],
	},
];

function renderTab( overrides = {}, hooks = {} ) {
	useAiProviders.mockReturnValue( {
		providers: PROVIDERS,
		configured: false,
		provider: '',
		isLoading: false,
		error: null,
		...hooks.providers,
	} );
	const connection = {
		test: jest.fn().mockResolvedValue( null ),
		isTesting: false,
		result: null,
		error: null,
		reset: jest.fn(),
		...hooks.connection,
	};
	useTestAiConnection.mockReturnValue( connection );
	const props = {
		draft: { ai: { provider: '', model: '', instructions: '' } },
		locked: [],
		secrets: { 'ai.api_key': false },
		fieldErrors: {},
		onChange: jest.fn(),
		...overrides,
	};
	render( <AiTab { ...props } /> );
	return { props, connection };
}

describe( 'AiTab', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'renders the controls and the disclosure', () => {
		renderTab();
		expect( screen.getByLabelText( 'Provider' ) ).toHaveValue( '' );
		expect(
			screen.getByRole( 'option', { name: 'None (AI off)' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'option', { name: 'Anthropic' } )
		).toBeInTheDocument();
		expect( screen.getByLabelText( 'API key' ) ).toHaveValue( '' );
		expect( screen.getByText( 'No API key saved.' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Model' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Instructions' ) ).toBeInTheDocument();
		expect(
			screen.getByText( /sample records from your source are sent/i )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Test connection' } )
		).toBeDisabled();
	} );

	it( 'reports changes with section and name', () => {
		const { props } = renderTab();
		fireEvent.change( screen.getByLabelText( 'Provider' ), {
			target: { value: 'anthropic' },
		} );
		fireEvent.change( screen.getByLabelText( 'API key' ), {
			target: { value: 'sk-ant' },
		} );
		fireEvent.change( screen.getByLabelText( 'Model' ), {
			target: { value: 'claude-opus-5' },
		} );
		fireEvent.change( screen.getByLabelText( 'Instructions' ), {
			target: { value: 'Prefer SKU.' },
		} );
		expect( props.onChange ).toHaveBeenCalledWith(
			'ai',
			'provider',
			'anthropic'
		);
		expect( props.onChange ).toHaveBeenCalledWith(
			'ai',
			'api_key',
			'sk-ant'
		);
		expect( props.onChange ).toHaveBeenCalledWith(
			'ai',
			'model',
			'claude-opus-5'
		);
		expect( props.onChange ).toHaveBeenCalledWith(
			'ai',
			'instructions',
			'Prefer SKU.'
		);
	} );

	it( 'clears the model when the provider changes, but not when it stays the same', () => {
		const { props } = renderTab( {
			draft: {
				ai: { provider: 'openai', model: 'gpt-4o', instructions: '' },
			},
		} );

		fireEvent.change( screen.getByLabelText( 'Provider' ), {
			target: { value: 'anthropic' },
		} );
		expect( props.onChange ).toHaveBeenCalledWith( 'ai', 'model', '' );

		props.onChange.mockClear();
		fireEvent.change( screen.getByLabelText( 'Provider' ), {
			target: { value: 'openai' },
		} );
		expect( props.onChange ).not.toHaveBeenCalledWith( 'ai', 'model', '' );
	} );

	it( 'names the default model in the help text and offers suggestions', () => {
		renderTab( {
			draft: { ai: { provider: 'openai', model: '', instructions: '' } },
		} );
		expect(
			screen.getByText( /Leave empty to use gpt-4o-mini/ )
		).toBeInTheDocument();
		expect(
			document.querySelector( 'datalist option[value="gpt-4o"]' )
		).not.toBeNull();
	} );

	it( 'falls back to a built-in provider list with real defaults when the request fails', () => {
		renderTab(
			{
				draft: {
					ai: { provider: 'anthropic', model: '', instructions: '' },
				},
			},
			{
				providers: {
					providers: [],
					configured: false,
					provider: '',
					isLoading: false,
					error: { message: 'boom' },
				},
			}
		);
		expect(
			screen.getByRole( 'option', { name: 'Anthropic' } )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Leave empty to use claude-opus-5-5.' )
		).toBeInTheDocument();
	} );

	it( 'says the instructions reach Detect with AI only, not mapping suggestions', () => {
		renderTab( {
			draft: {
				ai: { provider: 'anthropic', model: '', instructions: '' },
			},
		} );
		expect(
			screen.getByText(
				'Used by Detect with AI only — for example which fields identify a record. Mapping suggestions don’t use them. Detect waits up to 90 seconds for an answer; on a host that stops requests sooner, choose a faster model.'
			)
		).toBeInTheDocument();
	} );

	it( 'tests the connection with the draft values and shows the outcome', async () => {
		const { connection } = renderTab( {
			draft: {
				ai: {
					provider: 'openai',
					api_key: 'sk-draft',
					model: 'gpt-4o',
					instructions: '',
				},
			},
		} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Test connection' } )
		);
		expect( connection.test ).toHaveBeenCalledWith( {
			provider: 'openai',
			api_key: 'sk-draft',
			model: 'gpt-4o',
		} );
	} );

	it( 'omits an untouched key so the server uses the stored one', () => {
		const { connection } = renderTab( {
			draft: { ai: { provider: 'openai', model: '', instructions: '' } },
			secrets: { 'ai.api_key': true },
		} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Test connection' } )
		);
		expect( connection.test ).toHaveBeenCalledWith( {
			provider: 'openai',
			model: '',
		} );
		expect(
			screen.getByText( 'An API key is saved.' )
		).toBeInTheDocument();
	} );

	it( 'shows success with a warning for an unlisted model, and provider errors', () => {
		renderTab(
			{
				draft: {
					ai: {
						provider: 'openai',
						model: 'gpt-nope',
						instructions: '',
					},
				},
			},
			{
				connection: {
					result: {
						ok: true,
						models_count: 12,
						model_listed: false,
						model: 'gpt-nope',
					},
				},
			}
		);
		expect(
			screen.getAllByText( /Connected\. 12 models available\./ ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.getAllByText( /"gpt-nope" is not in the provider's list/ )
				.length
		).toBeGreaterThan( 0 );
	} );

	it( 'shows the provider error', () => {
		renderTab(
			{
				draft: {
					ai: { provider: 'openai', model: '', instructions: '' },
				},
			},
			{
				connection: {
					error: {
						message:
							'The AI provider answered 401: Incorrect API key provided: ***',
					},
				},
			}
		);
		expect( screen.getAllByText( /answered 401/ ).length ).toBeGreaterThan(
			0
		);
	} );

	it( 'locks the key when a constant defines it', () => {
		renderTab( {
			locked: [ 'ai.api_key' ],
			secrets: { 'ai.api_key': true },
		} );
		expect( screen.getByLabelText( 'API key' ) ).toBeDisabled();
		expect(
			screen.getByText( 'Defined in wp-config.php.' )
		).toBeInTheDocument();
	} );

	it( 'shows inline errors under the fields they name', () => {
		renderTab( {
			fieldErrors: {
				'ai.provider': 'invalid',
				'ai.instructions': 'range',
			},
		} );
		expect(
			screen.getAllByText( 'Enter a valid value.' ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.getAllByText( 'This value is out of range.' ).length
		).toBeGreaterThan( 0 );
	} );
} );
