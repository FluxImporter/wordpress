jest.mock( '../create-import/hooks/useCreateImport.js', () => ( {
	__esModule: true,
	useCreateImport: jest.fn(),
} ) );

jest.mock( '../shared/usePostTypes.js', () => ( {
	__esModule: true,
	usePostTypes: () => ( { postTypes: [], isLoading: false, error: null } ),
} ) );

jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: () => ( { taxonomies: [], isLoading: false, error: null } ),
} ) );

import { render, screen, fireEvent, within } from '@testing-library/react';
import { useCreateImport } from '../create-import/hooks/useCreateImport.js';
import { CreateImportPage } from '../create-import/CreateImportPage.jsx';

function mockHook( overrides = {} ) {
	useCreateImport.mockReturnValue( {
		name: '',
		description: '',
		currentStep: 0,
		status: 'draft',
		isSaving: false,
		error: null,
		sourceConfig: { type: '' },
		destinationType: '',
		postType: '',
		taxonomy: '',
		setName: jest.fn(),
		setDescription: jest.fn(),
		goToStep: jest.fn(),
		setSourceType: jest.fn(),
		setDestinationType: jest.fn(),
		setPostType: jest.fn(),
		setTaxonomy: jest.fn(),
		saveAsDraft: jest.fn().mockResolvedValue( 'imp-new' ),
		...overrides,
	} );
}

describe( 'CreateImportPage', () => {
	let originalLocation;

	beforeEach( () => {
		useCreateImport.mockReset();
		// JSDOM throws "Not implemented: navigation" when assigning window.location.href.
		// Replace the location object so the redirect in handleSaveDraft is a no-op.
		originalLocation = window.location;
		delete window.location;
		window.location = { href: '' };
	} );

	afterEach( () => {
		window.location = originalLocation;
	} );

	it( 'renders the header, all five step labels, and the navigation', () => {
		mockHook();
		render( <CreateImportPage /> );
		expect(
			screen.getByRole( 'textbox', { name: /importer name/i } )
		).toBeInTheDocument();
		// Scope step-label assertions to the indicator nav so they don't collide with
		// the active step body's heading (which repeats the same label).
		const indicator = screen.getByRole( 'navigation', {
			name: /wizard steps/i,
		} );
		expect(
			within( indicator ).getByText( /choose data source/i )
		).toBeInTheDocument();
		expect(
			within( indicator ).getByText( /configure source/i )
		).toBeInTheDocument();
		expect(
			within( indicator ).getByText( /filters/i )
		).toBeInTheDocument();
		expect(
			within( indicator ).getByText( /set destination/i )
		).toBeInTheDocument();
		expect(
			within( indicator ).getByText( /map fields/i )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: /previous/i } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: /next/i } )
		).toBeInTheDocument();
	} );

	it( 'renders the current step body based on hook state', () => {
		mockHook( { currentStep: 3 } );
		render( <CreateImportPage /> );
		// Step 3 (zero-indexed) is DestinationStep.
		expect(
			screen.getByRole( 'heading', { name: /set destination/i } )
		).toBeInTheDocument();
		expect( screen.getByText( /^post$/i ) ).toBeInTheDocument();
	} );

	it( 'Save-as-Draft is disabled when name is empty', () => {
		mockHook( { name: '' } );
		render( <CreateImportPage /> );
		expect(
			screen.getByRole( 'button', { name: /save as draft/i } )
		).toBeDisabled();
	} );

	it( 'Save-as-Draft is enabled when name is non-empty', () => {
		mockHook( { name: 'Products' } );
		render( <CreateImportPage /> );
		expect(
			screen.getByRole( 'button', { name: /save as draft/i } )
		).toBeEnabled();
	} );

	it( 'clicking Save-as-Draft calls saveAsDraft on the hook', async () => {
		const saveAsDraft = jest.fn().mockResolvedValue( 'imp-new' );
		mockHook( { name: 'Products', saveAsDraft } );

		render( <CreateImportPage /> );
		fireEvent.click(
			screen.getByRole( 'button', { name: /save as draft/i } )
		);

		expect( saveAsDraft ).toHaveBeenCalled();
	} );

	it( 'Save-and-Run button is rendered as disabled with a tooltip', () => {
		mockHook( { name: 'Products' } );
		render( <CreateImportPage /> );
		const button = screen.getByRole( 'button', { name: /save & run/i } );
		expect( button ).toBeDisabled();
		expect( button ).toHaveAttribute(
			'title',
			expect.stringMatching( /complete all steps/i )
		);
	} );

	it( 'Step 1 renders the source picker with the wizard sourceConfig', () => {
		mockHook( { currentStep: 0, sourceConfig: { type: 'api' } } );
		render( <CreateImportPage /> );
		const apiCard = screen.getByText( 'API' ).closest( 'button' );
		expect( apiCard ).toHaveAttribute( 'data-selected', 'true' );
	} );

	it( 'Step 4 renders the destination picker with PostTypeSelector for post', () => {
		mockHook( { currentStep: 3, destinationType: 'post' } );
		render( <CreateImportPage /> );
		expect( screen.getByLabelText( /post type/i ) ).toBeInTheDocument();
	} );
} );
