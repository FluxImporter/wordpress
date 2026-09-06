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

jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: { get: jest.fn(), post: jest.fn(), patch: jest.fn() },
} ) );

import { render, screen, fireEvent, within } from '@testing-library/react';
import { useCreateImport } from '../create-import/hooks/useCreateImport.js';
import { restClient } from '../shared/restClient.js';
import { ConfigureSourceStep } from '../create-import/steps/ConfigureSourceStep.jsx';
import { FiltersStep } from '../create-import/steps/FiltersStep.jsx';
import { MappingStep } from '../create-import/steps/MappingStep.jsx';
import { CreateImportPage } from '../create-import/CreateImportPage.jsx';

const ROW = {
	id: 'imp-1',
	name: 'Products',
	description: 'from the feed',
	status: 'published',
	source_type: 'api',
	source_config: { url: 'https://api.test/x' },
	entity_type: 'post',
	post_type: 'post',
	settings: { taxonomy: '' },
	field_mapping: {
		title_source: 'name',
		filters: [ { field: 'category', operator: 'is', value: 'Lighting' } ],
		filter_logic: 'OR',
		sku: { field: 'meta:sku' },
	},
};

// Seed-aware so the edit-mode cases can assert what the wizard was handed
// without also unmocking the hook and re-testing its state management.
function mockHook( overrides = {} ) {
	useCreateImport.mockImplementation( ( seed = null ) => ( {
		name: seed?.name ?? '',
		description: seed?.description ?? '',
		currentStep: 0,
		status: seed?.status ?? 'draft',
		isSaving: false,
		error: null,
		validationErrors: [],
		sourceConfig: seed?.sourceConfig ?? { type: '' },
		filters: seed?.filters ?? [],
		filterLogic: seed?.filterLogic ?? 'AND',
		mapping: seed?.mapping ?? {},
		destinationType: seed?.destinationType ?? '',
		postType: seed?.postType ?? '',
		taxonomy: seed?.taxonomy ?? '',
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
		saveChanges: jest.fn().mockResolvedValue( 'imp-1' ),
		...overrides,
	} ) );
}

describe( 'CreateImportPage', () => {
	let originalLocation;

	beforeEach( () => {
		useCreateImport.mockReset();
		restClient.get.mockReset();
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

	it( 'does not fetch an importer when none was asked for', () => {
		mockHook();
		render( <CreateImportPage /> );

		expect( restClient.get ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: /save as draft/i } )
		).toBeInTheDocument();
	} );

	it( 'shows a loading state before the importer arrives', () => {
		mockHook();
		restClient.get.mockReturnValue( new Promise( () => {} ) );
		render( <CreateImportPage mode="edit" importerId="imp-1" /> );

		expect( screen.getByText( /loading/i ) ).toBeInTheDocument();
		expect( screen.queryByLabelText( 'Importer name' ) ).toBeNull();
		expect( useCreateImport ).not.toHaveBeenCalled();
	} );

	it( 'seeds the wizard from the loaded importer', async () => {
		mockHook();
		restClient.get.mockResolvedValue( ROW );
		render( <CreateImportPage mode="edit" importerId="imp-1" /> );

		expect(
			await screen.findByDisplayValue( 'Products' )
		).toBeInTheDocument();
		expect( restClient.get ).toHaveBeenCalledWith( 'importers/imp-1' );

		const [ seed, id ] = useCreateImport.mock.calls.at( -1 );
		expect( id ).toBe( 'imp-1' );
		expect( seed.sourceConfig ).toEqual( {
			type: 'api',
			url: 'https://api.test/x',
		} );
		expect( seed.filters ).toEqual( ROW.field_mapping.filters );
		expect( seed.filterLogic ).toBe( 'OR' );
		expect( seed.mapping.filters ).toBeUndefined();
	} );

	it( 'offers Save changes rather than Save as draft when editing', async () => {
		mockHook();
		restClient.get.mockResolvedValue( ROW );
		render( <CreateImportPage mode="edit" importerId="imp-1" /> );

		expect(
			await screen.findByRole( 'button', { name: /save changes/i } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: /save as draft/i } )
		).toBeNull();
	} );

	it( 'saving in edit mode PATCHes and stays on the page', async () => {
		const saveChanges = jest.fn().mockResolvedValue( 'imp-1' );
		const saveAsDraft = jest.fn();
		mockHook( { saveChanges, saveAsDraft } );
		restClient.get.mockResolvedValue( ROW );
		render( <CreateImportPage mode="edit" importerId="imp-1" /> );

		fireEvent.click(
			await screen.findByRole( 'button', { name: /save changes/i } )
		);

		expect( saveChanges ).toHaveBeenCalled();
		expect( saveAsDraft ).not.toHaveBeenCalled();
		expect( window.location.href ).toBe( '' );
	} );

	it( 'surfaces server validation errors from a refused save', async () => {
		mockHook( {
			validationErrors: [ 'unique_field: required' ],
		} );
		restClient.get.mockResolvedValue( ROW );
		render( <CreateImportPage mode="edit" importerId="imp-1" /> );

		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'unique_field: required'
		);
	} );

	it( 'explains a missing importer instead of dead-ending', async () => {
		mockHook();
		restClient.get.mockRejectedValue( { code: 'not_found', status: 404 } );
		render( <CreateImportPage mode="edit" importerId="gone" /> );

		expect(
			await screen.findByText( /no longer exists/i )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: /back to all importers/i } )
		).toHaveAttribute( 'href', 'admin.php?page=flux-importer' );
	} );

	it( 'offers a retry when the load fails for any other reason', async () => {
		mockHook();
		restClient.get.mockRejectedValue( {
			code: 'server_error',
			status: 500,
			message: 'Boom',
		} );
		render( <CreateImportPage mode="edit" importerId="imp-1" /> );

		const retry = await screen.findByRole( 'button', { name: /retry/i } );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( 'Boom' );

		restClient.get.mockResolvedValue( ROW );
		fireEvent.click( retry );

		expect(
			await screen.findByDisplayValue( 'Products' )
		).toBeInTheDocument();
		expect( restClient.get ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'does not turn the edit screen into a create form when no id is given', async () => {
		// A bookmarked admin.php?page=flux-importer-edit has no importer_id. Deriving
		// the mode from the id alone rendered the create wizard here, whose Save button
		// POSTs a duplicate importer.
		render( <CreateImportPage mode="edit" importerId="" /> );

		expect(
			await screen.findByText( /choose an importer to edit/i )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Save as draft' } )
		).toBeNull();
		expect( restClient.post ).not.toHaveBeenCalled();
	} );

	it( 'still renders the wizard on the create screen', () => {
		mockHook( { name: 'Products' } );
		render( <CreateImportPage /> );

		expect(
			screen.getByRole( 'button', { name: 'Save as draft' } )
		).toBeInTheDocument();
	} );

	it( 'tells the user when a save fails for a reason other than validation', async () => {
		// An edit deliberately does not navigate on success, so an unrendered error
		// makes a failed save indistinguishable from a successful one.
		restClient.get.mockResolvedValue( ROW );
		mockHook( {
			name: 'Products',
			error: { code: 'internal_error', message: 'The server exploded.' },
		} );

		render( <CreateImportPage mode="edit" importerId="imp-1" /> );

		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'The server exploded.'
		);
	} );
} );
