jest.mock( '../create-import/components/ApiSourceConfig.jsx', () => ( {
	__esModule: true,
	ApiSourceConfig: jest.fn( () => <div>api-form</div> ),
} ) );
jest.mock( '../create-import/components/FileSourceConfig.jsx', () => ( {
	__esModule: true,
	// pathKeyFor is real: ConfigureSourceStep imports it directly, and a
	// stubbed-out version here would silently stop proving the two agree.
	...jest.requireActual( '../create-import/components/FileSourceConfig.jsx' ),
	FileSourceConfig: jest.fn( () => <div>file-form</div> ),
} ) );
jest.mock( '../shared/useDetectSetup.js', () => ( {
	__esModule: true,
	useDetectSetup: jest.fn(),
} ) );
jest.mock( '../shared/usePostTypes.js', () => ( {
	__esModule: true,
	usePostTypes: jest.fn(),
} ) );
jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: jest.fn(),
} ) );

import { render, screen, fireEvent, act } from '@testing-library/react';
import { ConfigureSourceStep } from '../create-import/steps/ConfigureSourceStep.jsx';
import { ApiSourceConfig } from '../create-import/components/ApiSourceConfig.jsx';
import { FileSourceConfig } from '../create-import/components/FileSourceConfig.jsx';
import { useDetectSetup } from '../shared/useDetectSetup.js';
import { usePostTypes } from '../shared/usePostTypes.js';
import { useTaxonomies } from '../shared/useTaxonomies.js';

const PROPOSAL = {
	entity_type: 'post',
	post_type: 'product',
	taxonomy: '',
	record_path: 'products',
	unique_fields: [ 'sku' ],
	confidence: 0.82,
	reasoning: 'r',
	dropped: [],
};

describe( 'ConfigureSourceStep', () => {
	let detectMock;
	let resetMock;
	let setDestinationType;
	let setPostType;
	let setTaxonomy;
	let updateMapping;
	let updateSourceConfig;

	beforeEach( () => {
		ApiSourceConfig.mockClear();
		FileSourceConfig.mockClear();
		detectMock = jest.fn();
		resetMock = jest.fn();
		setDestinationType = jest.fn();
		setPostType = jest.fn();
		setTaxonomy = jest.fn();
		updateMapping = jest.fn();
		updateSourceConfig = jest.fn();
		window.fluxImporterMain = { aiConfigured: '1' };
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: null,
			error: null,
			reset: resetMock,
		} );
		usePostTypes.mockReturnValue( {
			postTypes: [],
			isLoading: false,
			error: null,
		} );
		useTaxonomies.mockReturnValue( {
			taxonomies: [],
			isLoading: false,
			error: null,
		} );
	} );

	const baseProps = ( overrides = {} ) => ( {
		sourceConfig: { type: 'api', url: 'https://x' },
		updateSourceConfig,
		destinationType: '',
		postType: '',
		taxonomy: '',
		mapping: {},
		setDestinationType,
		setPostType,
		setTaxonomy,
		updateMapping,
		...overrides,
	} );

	const renderIt = ( overrides = {} ) =>
		render( <ConfigureSourceStep { ...baseProps( overrides ) } /> );

	it( 'renders the "pick a source" hint when type is empty, with no Detect button', () => {
		renderIt( { sourceConfig: { type: '' } } );
		expect(
			screen.getByText( /pick a source type in step 1/i )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Detect setup' } )
		).not.toBeInTheDocument();
	} );

	it( 'renders ApiSourceConfig when type is "api"', () => {
		const cfg = { type: 'api', url: 'https://x' };
		renderIt( { sourceConfig: cfg } );
		expect( screen.getByText( 'api-form' ) ).toBeInTheDocument();
		expect( ApiSourceConfig ).toHaveBeenCalled();
		const lastProps = ApiSourceConfig.mock.calls.at( -1 )[ 0 ];
		expect( lastProps.sourceConfig ).toBe( cfg );

		lastProps.updateSourceConfig( { url: 'https://y' } );
		expect( updateSourceConfig ).toHaveBeenCalledWith( {
			url: 'https://y',
		} );
	} );

	it( 'renders FileSourceConfig when type is "file"', () => {
		renderIt( { sourceConfig: { type: 'file' } } );
		expect( screen.getByText( 'file-form' ) ).toBeInTheDocument();
		expect( FileSourceConfig ).toHaveBeenCalled();
	} );

	it( 'tells the user when a source type ships no configuration screen', () => {
		renderIt( { sourceConfig: { type: 'database' } } );
		expect(
			screen.getByText( /no configuration screen/i )
		).toBeInTheDocument();
		expect( screen.getByText( /database/ ) ).toBeInTheDocument();
	} );

	it( 'renders the Detect setup button above the type-specific component for an api source', () => {
		const { container } = renderIt( {
			sourceConfig: { type: 'api', url: 'https://x' },
		} );
		const html = container.innerHTML;
		expect( html.indexOf( 'Detect setup' ) ).toBeGreaterThan( -1 );
		expect( html.indexOf( 'Detect setup' ) ).toBeLessThan(
			html.indexOf( 'api-form' )
		);
	} );

	it( 'renders the Detect setup button above the type-specific component for a file source', () => {
		const { container } = renderIt( {
			sourceConfig: { type: 'file', file_id: 1 },
		} );
		const html = container.innerHTML;
		expect( html.indexOf( 'Detect setup' ) ).toBeGreaterThan( -1 );
		expect( html.indexOf( 'Detect setup' ) ).toBeLessThan(
			html.indexOf( 'file-form' )
		);
	} );

	it( 'disables the button when AI is not configured', () => {
		window.fluxImporterMain = { aiConfigured: false };
		renderIt( { sourceConfig: { type: 'api', url: 'https://x' } } );
		expect(
			screen.getByRole( 'button', { name: 'Detect setup' } )
		).toBeDisabled();
	} );

	it( 'disables the button for a file source with no file_id', () => {
		renderIt( { sourceConfig: { type: 'file' } } );
		expect(
			screen.getByRole( 'button', { name: 'Detect setup' } )
		).toBeDisabled();
	} );

	it( 'disables the button for an api source with no url', () => {
		renderIt( { sourceConfig: { type: 'api' } } );
		expect(
			screen.getByRole( 'button', { name: 'Detect setup' } )
		).toBeDisabled();
	} );

	it( 'clicking the button calls detect with { type, config } taken from sourceConfig', () => {
		const sourceConfig = {
			type: 'file',
			file_id: 5,
			file_type: 'json',
		};
		renderIt( { sourceConfig } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Detect setup' } )
		);
		expect( detectMock ).toHaveBeenCalledWith( {
			type: 'file',
			config: sourceConfig,
		} );
	} );

	it( 'renders the proposal and writes nothing until Apply is clicked', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
		} );

		expect(
			screen.getByRole( 'button', { name: 'Apply' } )
		).toBeInTheDocument();
		expect( setDestinationType ).not.toHaveBeenCalled();
		expect( setPostType ).not.toHaveBeenCalled();
		expect( setTaxonomy ).not.toHaveBeenCalled();
		expect( updateSourceConfig ).not.toHaveBeenCalled();
		expect( updateMapping ).not.toHaveBeenCalled();
	} );

	it( 'Apply spreads the existing mapping before adding the detected unique fields', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		const mapping = { sku: { field: 'meta_sku' } };
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
			mapping,
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		expect( setDestinationType ).toHaveBeenCalledWith( 'post' );
		expect( setPostType ).toHaveBeenCalledWith( 'product' );
		// Not cleared: the proposal names no taxonomy, and Apply writes only what the
		// proposal actually carries.
		expect( setTaxonomy ).not.toHaveBeenCalled();
		expect( updateSourceConfig ).toHaveBeenCalledWith( {
			data_path: 'products',
		} );
		expect( updateMapping ).toHaveBeenCalledWith( {
			sku: { field: 'meta_sku' },
			unique_fields: [ 'sku' ],
		} );
		expect( resetMock ).toHaveBeenCalled();
	} );

	it( 'Apply writes element_path for an XML file source', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'xml' },
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		expect( updateSourceConfig ).toHaveBeenCalledWith( {
			element_path: 'products',
		} );
	} );

	it( 'Apply writes data_path for a JSON file source', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		expect( updateSourceConfig ).toHaveBeenCalledWith( {
			data_path: 'products',
		} );
	} );

	it( 'opens the confirm dialog before overwriting an existing destination, and applies only after confirming', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
			destinationType: 'user',
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		expect( setDestinationType ).not.toHaveBeenCalled();
		expect( updateSourceConfig ).not.toHaveBeenCalled();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Apply anyway' } )
		);

		expect( setDestinationType ).toHaveBeenCalledWith( 'post' );
		expect( updateSourceConfig ).toHaveBeenCalledWith( {
			data_path: 'products',
		} );
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'opens the confirm dialog before overwriting existing unique fields', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
			mapping: { unique_fields: [ 'id' ] },
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		expect( updateMapping ).not.toHaveBeenCalled();
	} );

	it( 'cancelling the confirm dialog leaves the proposal standing and applies nothing', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
			destinationType: 'user',
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( setDestinationType ).not.toHaveBeenCalled();
		expect( resetMock ).not.toHaveBeenCalled();
		expect(
			screen.getByRole( 'button', { name: 'Apply' } )
		).toBeInTheDocument();
	} );

	it( 'Dismiss clears the proposal without writing anything', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Dismiss' } ) );

		expect( resetMock ).toHaveBeenCalled();
		expect( setDestinationType ).not.toHaveBeenCalled();
		expect( setPostType ).not.toHaveBeenCalled();
		expect( setTaxonomy ).not.toHaveBeenCalled();
		expect( updateSourceConfig ).not.toHaveBeenCalled();
		expect( updateMapping ).not.toHaveBeenCalled();
	} );

	it( 'a 409 renders the Connect a provider message with a Settings link', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: null,
			error: {
				status: 409,
				message: 'Connect an AI provider under Settings → AI first.',
			},
			reset: resetMock,
		} );
		renderIt( { sourceConfig: { type: 'api', url: 'https://x' } } );

		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			/Connect an AI provider under Settings/
		);
		expect(
			screen.getByRole( 'link', { name: /Open Settings/ } )
		).toHaveAttribute(
			'href',
			expect.stringContaining( 'page=flux-importer-settings' )
		);
	} );

	it( 'editing the source config by hand clears a standing proposal', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( { sourceConfig: { type: 'api', url: 'https://x' } } );

		const lastProps = ApiSourceConfig.mock.calls.at( -1 )[ 0 ];
		act( () => lastProps.updateSourceConfig( { url: 'https://y' } ) );

		expect( resetMock ).toHaveBeenCalled();
		expect( updateSourceConfig ).toHaveBeenCalledWith( {
			url: 'https://y',
		} );
	} );

	it( 'opens the confirm dialog when the proposal would change an existing record path, with no destination set', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: { ...PROPOSAL, record_path: 'new-products' },
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: {
				type: 'file',
				file_id: 1,
				file_type: 'json',
				data_path: 'old-products',
			},
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		expect( updateSourceConfig ).not.toHaveBeenCalled();
	} );

	it( 'does not open the confirm dialog when the proposed record path matches the existing one', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: { ...PROPOSAL, record_path: 'products' },
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: {
				type: 'file',
				file_id: 1,
				file_type: 'json',
				data_path: 'products',
			},
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( updateSourceConfig ).toHaveBeenCalledWith( {
			data_path: 'products',
		} );
	} );

	it( 'does not open the confirm dialog merely because a record path already exists', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: { ...PROPOSAL, record_path: '' },
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: {
				type: 'file',
				file_id: 1,
				file_type: 'json',
				data_path: 'old-products',
			},
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'passes the postTypes and taxonomies rows through to the proposal card', () => {
		usePostTypes.mockReturnValue( {
			postTypes: [ { slug: 'product', label: 'Product' } ],
			isLoading: false,
			error: null,
		} );
		useTaxonomies.mockReturnValue( {
			taxonomies: [ { slug: 'product', label: 'Should not match' } ],
			isLoading: false,
			error: null,
		} );
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
		} );

		expect( screen.getByText( 'Post → Product' ) ).toBeInTheDocument();
	} );

	it( 'threads the existing data_path as currentPath for a non-XML file source', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: { ...PROPOSAL, record_path: 'products' },
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: {
				type: 'file',
				file_id: 1,
				file_type: 'json',
				data_path: 'products',
			},
		} );

		expect( screen.queryByText( /Record path:/ ) ).not.toBeInTheDocument();
	} );

	it( 'threads the existing element_path as currentPath for an XML file source', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: { ...PROPOSAL, record_path: 'items/item' },
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: {
				type: 'file',
				file_id: 1,
				file_type: 'xml',
				element_path: 'items/item',
			},
		} );

		expect( screen.queryByText( /Record path:/ ) ).not.toBeInTheDocument();
	} );

	it( 'threads a differing element_path as currentPath for an XML file source', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: { ...PROPOSAL, record_path: 'items/item' },
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: {
				type: 'file',
				file_id: 1,
				file_type: 'xml',
				element_path: 'old/item',
			},
		} );

		expect(
			screen.getByText( /Record path: items\/item/ )
		).toBeInTheDocument();
	} );

	it( 'shows a status line after Apply, naming where the values went, and hides the card', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			/Check the destination on Step 4 and the unique fields on Step 5/
		);
		expect(
			screen.queryByRole( 'button', { name: 'Apply' } )
		).not.toBeInTheDocument();
	} );

	it( 'clears the applied status when a new detection starts', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );
		expect( screen.getByRole( 'status' ) ).toBeInTheDocument();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Detect setup' } )
		);

		expect( screen.queryByRole( 'status' ) ).not.toBeInTheDocument();
		expect( detectMock ).toHaveBeenCalled();
	} );

	it( 'Apply leaves a configured post type intact when the proposal names none', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: { ...PROPOSAL, post_type: '' },
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
			destinationType: 'post',
			postType: 'product',
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Apply anyway' } )
		);

		expect( setDestinationType ).toHaveBeenCalledWith( 'post' );
		expect( setPostType ).not.toHaveBeenCalled();
	} );

	it( 'Apply leaves a configured taxonomy intact when the proposal names none', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: {
				...PROPOSAL,
				entity_type: 'term',
				post_type: '',
				taxonomy: '',
			},
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
			destinationType: 'term',
			taxonomy: 'category',
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Apply anyway' } )
		);

		expect( setDestinationType ).toHaveBeenCalledWith( 'term' );
		expect( setTaxonomy ).not.toHaveBeenCalled();
	} );

	it( 'the dialog names only the destination when nothing else would change', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: { ...PROPOSAL, record_path: '', unique_fields: [] },
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
			destinationType: 'user',
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		const dialog = screen.getByRole( 'dialog' );
		expect( dialog ).toHaveTextContent(
			'This overwrites the destination already set on this importer.'
		);
	} );

	it( 'the dialog names all three terms when all three would change', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: {
				type: 'file',
				file_id: 1,
				file_type: 'json',
				data_path: 'old-products',
			},
			destinationType: 'user',
			mapping: { unique_fields: [ 'id' ] },
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		expect( screen.getByRole( 'dialog' ) ).toHaveTextContent(
			'This overwrites the destination, the record path and the unique fields already set on this importer.'
		);
	} );

	it( 'does not ask before an Apply that would overwrite nothing', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: { ...PROPOSAL, record_path: '', unique_fields: [] },
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
			mapping: { unique_fields: [ 'id' ] },
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );

		// The proposal carries no unique fields, so updateMapping is skipped and the
		// existing ones survive: there is nothing to warn about.
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		expect( updateMapping ).not.toHaveBeenCalled();
		expect( setDestinationType ).toHaveBeenCalledWith( 'post' );
	} );

	it( 'an auto-detected record path does not clear the applied status', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'json' },
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );
		expect( screen.getByRole( 'status' ) ).toBeInTheDocument();

		const lastProps = FileSourceConfig.mock.calls.at( -1 )[ 0 ];
		act( () =>
			lastProps.updateSourceConfig(
				{ data_path: 'detected' },
				{ autoDetected: true }
			)
		);

		expect( screen.getByRole( 'status' ) ).toBeInTheDocument();
		expect( updateSourceConfig ).toHaveBeenCalledWith( {
			data_path: 'detected',
		} );
	} );

	it( 'a hand edit on a file source still clears the applied status', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( {
			sourceConfig: { type: 'file', file_id: 1, file_type: 'csv' },
		} );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );
		expect( screen.getByRole( 'status' ) ).toBeInTheDocument();

		const lastProps = FileSourceConfig.mock.calls.at( -1 )[ 0 ];
		act( () => lastProps.updateSourceConfig( { delimiter: ';' } ) );

		expect( screen.queryByRole( 'status' ) ).not.toBeInTheDocument();
	} );

	it( 'clears the applied status when the source config is edited by hand', () => {
		useDetectSetup.mockReturnValue( {
			detect: detectMock,
			isLoading: false,
			result: PROPOSAL,
			error: null,
			reset: resetMock,
		} );
		renderIt( { sourceConfig: { type: 'api', url: 'https://x' } } );

		fireEvent.click( screen.getByRole( 'button', { name: 'Apply' } ) );
		expect( screen.getByRole( 'status' ) ).toBeInTheDocument();

		const lastProps = ApiSourceConfig.mock.calls.at( -1 )[ 0 ];
		act( () => lastProps.updateSourceConfig( { url: 'https://y' } ) );

		expect( screen.queryByRole( 'status' ) ).not.toBeInTheDocument();
	} );
} );
