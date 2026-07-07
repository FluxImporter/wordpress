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

jest.mock( '../create-import/steps/ConfigureSourceStep.jsx', () => ( {
	__esModule: true,
	ConfigureSourceStep: jest.fn( () => <div>configure-source-stub</div> ),
} ) );

jest.mock( '../create-import/steps/FiltersStep.jsx', () => ( {
	__esModule: true,
	FiltersStep: jest.fn( () => <div>filters-stub</div> ),
} ) );

jest.mock( '../create-import/steps/MappingStep.jsx', () => ( {
	__esModule: true,
	MappingStep: jest.fn( () => <div>mapping-stub</div> ),
} ) );

import { render, screen, fireEvent, within } from '@testing-library/react';
import { useCreateImport } from '../create-import/hooks/useCreateImport.js';
import { ConfigureSourceStep } from '../create-import/steps/ConfigureSourceStep.jsx';
import { FiltersStep } from '../create-import/steps/FiltersStep.jsx';
import { MappingStep } from '../create-import/steps/MappingStep.jsx';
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
		filters: [],
		filterLogic: 'AND',
		mapping: {},
		destinationType: '',
		postType: '',
		taxonomy: '',
		setName: jest.fn(),
		setDescription: jest.fn(),
		goToStep: jest.fn(),
		setSourceType: jest.fn(),
		updateSourceConfig: jest.fn(),
		updateFilters: jest.fn(),
		setFilterLogic: jest.fn(),
		updateMapping: jest.fn(),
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
		ConfigureSourceStep.mockClear();
		FiltersStep.mockClear();
		MappingStep.mockClear();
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

	it( 'Step 2 receives sourceConfig + updateSourceConfig', () => {
		mockHook( { currentStep: 1 } );
		render( <CreateImportPage /> );

		expect( ConfigureSourceStep ).toHaveBeenCalled();
		const lastProps =
			ConfigureSourceStep.mock.calls[
				ConfigureSourceStep.mock.calls.length - 1
			][ 0 ];
		expect( lastProps.sourceConfig ).toBeDefined();
		expect( typeof lastProps.updateSourceConfig ).toBe( 'function' );
	} );

	it( 'Step 3 receives sourceConfig + filters + filterLogic + setters', () => {
		mockHook( {
			currentStep: 2,
			sourceConfig: { type: 'api', url: 'https://x' },
			filters: [
				{ field: 'status', operator: 'equals', value: 'published' },
			],
			filterLogic: 'AND',
		} );
		render( <CreateImportPage /> );

		expect( FiltersStep ).toHaveBeenCalled();
		const lastProps =
			FiltersStep.mock.calls[ FiltersStep.mock.calls.length - 1 ][ 0 ];
		expect( lastProps.sourceConfig ).toEqual( {
			type: 'api',
			url: 'https://x',
		} );
		expect( lastProps.filters ).toEqual( [
			{ field: 'status', operator: 'equals', value: 'published' },
		] );
		expect( lastProps.filterLogic ).toBe( 'AND' );
		expect( typeof lastProps.updateFilters ).toBe( 'function' );
		expect( typeof lastProps.setFilterLogic ).toBe( 'function' );
	} );

	it( 'Step 5 receives sourceConfig + filters + destination + mapping + updateMapping', () => {
		mockHook( {
			currentStep: 4,
			sourceConfig: { type: 'api', url: 'https://x' },
			filters: [ { field: 'status', operator: 'equals', value: 'x' } ],
			filterLogic: 'OR',
			destinationType: 'post',
			postType: 'post',
			taxonomy: '',
			mapping: { title_source: 'name', name: 'post_title' },
		} );
		render( <CreateImportPage /> );

		expect( MappingStep ).toHaveBeenCalled();
		const lastProps =
			MappingStep.mock.calls[ MappingStep.mock.calls.length - 1 ][ 0 ];
		expect( lastProps.sourceConfig ).toEqual( {
			type: 'api',
			url: 'https://x',
		} );
		expect( lastProps.filters ).toEqual( [
			{ field: 'status', operator: 'equals', value: 'x' },
		] );
		expect( lastProps.filterLogic ).toBe( 'OR' );
		expect( lastProps.destinationType ).toBe( 'post' );
		expect( lastProps.postType ).toBe( 'post' );
		expect( lastProps.taxonomy ).toBe( '' );
		expect( lastProps.mapping ).toEqual( {
			title_source: 'name',
			name: 'post_title',
		} );
		expect( typeof lastProps.updateMapping ).toBe( 'function' );
	} );
} );
