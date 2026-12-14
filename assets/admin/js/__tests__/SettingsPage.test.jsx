jest.mock( '../settings/hooks/useSettings.js', () => {
	const actual = jest.requireActual( '../settings/hooks/useSettings.js' );
	return {
		__esModule: true,
		SETTINGS_PHASES: actual.SETTINGS_PHASES,
		normalizeEnvelope: actual.normalizeEnvelope,
		useSettings: jest.fn(),
	};
} );

import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { SettingsPage } from '../settings/SettingsPage.jsx';
import { SETTINGS_PHASES, useSettings } from '../settings/hooks/useSettings.js';

const VALUES = {
	general: { chunk_size: 50 },
	queue: { redis_host: '', redis_port: 6379 },
};

function mockHook( overrides = {} ) {
	const hook = {
		phase: SETTINGS_PHASES.READY,
		values: VALUES,
		locked: [],
		secrets: { 'queue.redis_password': false },
		error: null,
		save: jest.fn().mockResolvedValue( {} ),
		reset: jest.fn().mockResolvedValue( {} ),
		reload: jest.fn(),
		...overrides,
	};
	useSettings.mockReturnValue( hook );
	return hook;
}

async function renderPage() {
	let view;
	await act( async () => {
		view = render( <SettingsPage /> );
	} );
	return view;
}

// General offers no text field since the chunk size went (Task 24d): the AI tab's Instructions is
// the field these tests edit (shown while WordPress's AI Client is there).
async function editModel( value ) {
	if ( ! screen.queryByLabelText( 'Instructions' ) ) {
		await act( async () => {
			fireEvent.click( screen.getByRole( 'tab', { name: 'AI' } ) );
		} );
	}
	await act( async () => {
		fireEvent.change( screen.getByLabelText( 'Instructions' ), {
			target: { value },
		} );
	} );
}

async function openAdvanced() {
	await act( async () => {
		fireEvent.click( screen.getByRole( 'tab', { name: 'Advanced' } ) );
	} );
	await waitFor( () =>
		expect(
			screen.getByRole( 'button', { name: 'Reset to defaults' } )
		).toBeInTheDocument()
	);
}

describe( 'SettingsPage', () => {
	beforeEach( () => {
		useSettings.mockReset();
		window.fluxImporterMain = {
			ai: { available: true, reason: null, message: null },
		};
	} );

	afterEach( () => {
		delete window.fluxImporterMain;
	} );

	it( 'shows a loading state', async () => {
		mockHook( { phase: SETTINGS_PHASES.LOADING, values: {} } );
		await renderPage();
		expect( screen.getByText( 'Loading settings…' ) ).toBeInTheDocument();
	} );

	it( 'shows a failed load with a retry', async () => {
		const hook = mockHook( {
			phase: SETTINGS_PHASES.ERROR,
			values: {},
			error: { message: 'boom' },
		} );
		await renderPage();
		// Notice also speaks its text into an a11y live region, so query for all.
		expect( screen.getAllByText( 'boom' ).length ).toBeGreaterThan( 0 );
		fireEvent.click( screen.getByRole( 'button', { name: 'Retry' } ) );
		expect( hook.reload ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'renders both tabs and disables Save until something changes', async () => {
		mockHook();
		await renderPage();

		expect(
			screen.getByRole( 'tab', { name: 'General' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'tab', { name: 'Advanced' } )
		).toBeInTheDocument();
		const save = screen.getByRole( 'button', { name: 'Save settings' } );
		expect( save ).toBeDisabled();

		await editModel( 'gpt-test' );
		expect( save ).not.toBeDisabled();
	} );

	it( 'shows the AI tab with no provider, key or model of its own', async () => {
		mockHook();
		await renderPage();

		expect( screen.getByRole( 'tab', { name: 'AI' } ) ).toBeInTheDocument();

		await act( async () => {
			fireEvent.click( screen.getByRole( 'tab', { name: 'AI' } ) );
		} );

		expect( screen.getByLabelText( 'Instructions' ) ).toBeInTheDocument();
		expect( screen.queryByLabelText( 'Provider' ) ).not.toBeInTheDocument();
		expect( screen.queryByLabelText( 'Model' ) ).not.toBeInTheDocument();
	} );

	it( 'saves only what changed and confirms', async () => {
		const hook = mockHook();
		await renderPage();

		await editModel( 'gpt-test' );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save settings' } )
			);
		} );

		expect( hook.save ).toHaveBeenCalledWith( {
			ai: { instructions: 'gpt-test' },
		} );
		expect(
			screen.getAllByText( 'Settings saved.' ).length
		).toBeGreaterThan( 0 );
	} );

	it( 'puts a 422 under the field it names and shows no page error', async () => {
		const hook = mockHook( {
			save: jest.fn().mockRejectedValue( {
				code: 'validation_failed',
				message: 'Settings are not valid',
				status: 422,
				data: { errors: { 'ai.instructions': 'range' } },
			} ),
		} );
		await renderPage();

		await editModel( 'x' );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save settings' } )
			);
		} );

		expect( hook.save ).toHaveBeenCalledTimes( 1 );
		expect(
			screen.getAllByText( 'This value is out of range.' ).length
		).toBeGreaterThan( 0 );
		expect(
			screen.queryAllByText( 'Settings are not valid' )
		).toHaveLength( 0 );
	} );

	it( 'shows any other save failure as a page notice', async () => {
		mockHook( {
			save: jest.fn().mockRejectedValue( {
				code: 'network_error',
				message: 'offline',
				status: 0,
			} ),
		} );
		await renderPage();

		await editModel( 'gpt-test' );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save settings' } )
			);
		} );

		expect( screen.getAllByText( 'offline' ).length ).toBeGreaterThan( 0 );
	} );

	it( 'resyncs the draft when the hook adopts new values', async () => {
		const hook = mockHook();
		const view = await renderPage();
		await editModel( 'gpt-test' );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save settings' } )
			);
		} );
		expect( hook.save ).toHaveBeenCalledTimes( 1 );

		// The save resolved, so the hook has adopted the server's envelope and the
		// page renders again with it. That render is what the draft must follow.
		mockHook( { values: { ...VALUES, ai: { instructions: 'gpt-test' } } } );
		await act( async () => {
			view.rerender( <SettingsPage /> );
		} );

		expect( screen.getByLabelText( 'Instructions' ) ).toHaveValue(
			'gpt-test'
		);
		expect(
			screen.getByRole( 'button', { name: 'Save settings' } )
		).toBeDisabled();
	} );

	it( 'Reset to defaults is disabled while a save is in flight', async () => {
		mockHook( { save: jest.fn( () => new Promise( () => {} ) ) } );
		await renderPage();

		await editModel( 'gpt-test' );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save settings' } )
			);
		} );
		await openAdvanced();

		expect(
			screen.getByRole( 'button', { name: 'Reset to defaults' } )
		).toBeDisabled();
	} );

	it( 'editing a field clears its inline error', async () => {
		mockHook( {
			save: jest.fn().mockRejectedValue( {
				code: 'validation_failed',
				message: 'Settings are not valid',
				status: 422,
				data: { errors: { 'ai.instructions': 'range' } },
			} ),
		} );
		await renderPage();

		await editModel( 'x' );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save settings' } )
			);
		} );
		expect(
			screen.getAllByText( 'This value is out of range.' ).length
		).toBeGreaterThan( 0 );

		await editModel( 'gpt-test' );

		// The a11y live region keeps whatever the Notice last spoke, so ignore it:
		// the assertion is about the message under the field, which is gone.
		expect(
			screen.queryAllByText( 'This value is out of range.', {
				ignore: '.a11y-speak-region',
			} )
		).toHaveLength( 0 );
	} );

	it( 'a 422 without a field map shows a page notice', async () => {
		mockHook( {
			save: jest.fn().mockRejectedValue( {
				code: 'validation_failed',
				message: 'Settings are not valid',
				status: 422,
				data: { errors: {} },
			} ),
		} );
		await renderPage();

		await editModel( 'gpt-test' );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Save settings' } )
			);
		} );

		expect(
			screen.getAllByText( 'Settings are not valid' ).length
		).toBeGreaterThan( 0 );
	} );

	it( 'shows the AI status from the server on the AI tab', async () => {
		window.fluxImporterMain = {
			ai: {
				available: false,
				reason: 'no_provider',
				message:
					'Connect an AI provider under Settings → Connectors to use AI suggestions.',
			},
			connectorsUrl: '/wp-admin/options-connectors.php',
		};
		mockHook();
		await renderPage();
		await act( async () => {
			fireEvent.click( screen.getByRole( 'tab', { name: 'AI' } ) );
		} );

		expect(
			screen.getAllByText( /Connect an AI provider under Settings/ )[ 0 ]
		).toBeInTheDocument();
		expect( screen.queryByLabelText( 'API key' ) ).not.toBeInTheDocument();
		delete window.fluxImporterMain;
	} );

	it( 'shows no Redis queue on the Advanced tab', async () => {
		mockHook( { secrets: { 'queue.redis_password': true } } );
		await renderPage();
		await openAdvanced();

		expect( screen.queryByText( /Redis/ ) ).not.toBeInTheDocument();
	} );

	it( 'asks before resetting, then resets and confirms', async () => {
		const hook = mockHook();
		await renderPage();
		await openAdvanced();

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Reset to defaults' } )
			);
		} );
		expect( hook.reset ).not.toHaveBeenCalled();

		const dialog = await screen.findByRole( 'dialog', {
			name: 'Reset settings?',
		} );
		await act( async () => {
			fireEvent.click(
				within( dialog ).getByRole( 'button', {
					name: 'Reset to defaults',
				} )
			);
		} );

		expect( hook.reset ).toHaveBeenCalledTimes( 1 );
		expect(
			screen.getAllByText( 'Settings reset to defaults.' ).length
		).toBeGreaterThan( 0 );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'cancelling the dialog resets nothing', async () => {
		const hook = mockHook();
		await renderPage();
		await openAdvanced();

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Reset to defaults' } )
			);
		} );
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Reset settings?',
		} );
		await act( async () => {
			fireEvent.click(
				within( dialog ).getByRole( 'button', { name: 'Cancel' } )
			);
		} );

		expect( hook.reset ).not.toHaveBeenCalled();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'turns on the Last import column for the post types the page was given', async () => {
		window.fluxImporterMain = {
			postTypes: [
				{ name: 'post', label: 'Posts' },
				{ name: 'page', label: 'Pages' },
			],
		};
		const hook = mockHook( {
			values: {
				...VALUES,
				general: { chunk_size: 50, last_import_columns: [] },
			},
		} );
		try {
			await renderPage();
			fireEvent.click(
				screen.getByRole( 'checkbox', { name: 'Pages' } )
			);
			await act( async () => {
				fireEvent.click(
					screen.getByRole( 'button', { name: 'Save settings' } )
				);
			} );
			expect( hook.save ).toHaveBeenCalledWith( {
				general: { last_import_columns: [ 'page' ] },
			} );
		} finally {
			delete window.fluxImporterMain;
		}
	} );
} );
