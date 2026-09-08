jest.mock( '../shared/useSourceFields.js', () => ( {
	__esModule: true,
	useSourceFields: jest.fn(),
} ) );
jest.mock( '../shared/useTransforms.js', () => ( {
	__esModule: true,
	useTransforms: jest.fn(),
} ) );
jest.mock( '../shared/useMappingPreview.js', () => ( {
	__esModule: true,
	useMappingPreview: jest.fn(),
} ) );
jest.mock( '../shared/useSuggestMappings.js', () => ( {
	__esModule: true,
	useSuggestMappings: jest.fn(),
} ) );
jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: () => ( {
		taxonomies: [],
		isLoading: false,
		error: null,
	} ),
} ) );

import { render, screen, act, fireEvent } from '@testing-library/react';
import { useSourceFields } from '../shared/useSourceFields.js';
import { useTransforms } from '../shared/useTransforms.js';
import { useMappingPreview } from '../shared/useMappingPreview.js';
import { useSuggestMappings } from '../shared/useSuggestMappings.js';
import { MappingStep } from '../create-import/steps/MappingStep.jsx';

describe( 'MappingStep', () => {
	let runPreviewMock;
	let suggestMock;

	beforeEach( () => {
		runPreviewMock = jest.fn();
		suggestMock = jest.fn();
		// The real enqueuer sends this through wp_localize_script(), which
		// casts every scalar to a string — a PHP true arrives as '1', not
		// the boolean true.
		window.fluxImporterMain = { aiConfigured: '1' };
		useSourceFields.mockReturnValue( {
			fields: [],
			records: [],
			isLoading: false,
			error: null,
		} );
		useTransforms.mockReturnValue( {
			transforms: [ 'trim', 'lowercase' ],
			isLoading: false,
			error: null,
		} );
		useMappingPreview.mockReturnValue( {
			preview: [],
			isLoading: false,
			error: null,
			run: runPreviewMock,
		} );
		useSuggestMappings.mockReturnValue( {
			suggest: suggestMock,
			isLoading: false,
			result: null,
			error: null,
			reset: jest.fn(),
		} );
	} );

	const renderIt = ( props = {} ) =>
		render(
			<MappingStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [] }
				filterLogic="AND"
				destinationType="post"
				postType="post"
				taxonomy=""
				mapping={ {} }
				updateMapping={ jest.fn() }
				{ ...props }
			/>
		);

	it( 'shows empty-state when sourceConfig is not runnable', () => {
		renderIt( { sourceConfig: { type: '' } } );
		expect(
			screen.getByText( /complete steps 2 and 4 first/i )
		).toBeInTheDocument();
	} );

	it( 'shows empty-state when destinationType is empty', () => {
		renderIt( { destinationType: '' } );
		expect(
			screen.getByText( /complete steps 2 and 4 first/i )
		).toBeInTheDocument();
	} );

	it( 'renders title source picker, content template, unique fields, mapping editor, and preview when runnable', () => {
		useSourceFields.mockReturnValue( {
			fields: [ 'id', 'title' ],
			isLoading: false,
			error: null,
		} );
		renderIt();
		expect( screen.getByLabelText( /title source/i ) ).toBeInTheDocument();
		expect(
			screen.getByLabelText( /content template/i )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: /^add mapping$/i } )
		).toBeInTheDocument();
		expect(
			screen.getByText( /add a mapping to see a preview/i )
		).toBeInTheDocument();
	} );

	it( 'shows the source-fields error in role=alert', () => {
		useSourceFields.mockReturnValue( {
			fields: [],
			isLoading: false,
			error: { message: 'sample failed' },
		} );
		renderIt();
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			/sample failed/i
		);
	} );

	it( 'debounces the mapping preview call 300ms after mapping change', () => {
		jest.useFakeTimers();
		useSourceFields.mockReturnValue( {
			fields: [ 'title' ],
			isLoading: false,
			error: null,
		} );
		const { rerender } = render(
			<MappingStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [] }
				filterLogic="AND"
				destinationType="post"
				postType="post"
				taxonomy=""
				mapping={ { title_source: 'title', title: 'post_title' } }
				updateMapping={ jest.fn() }
			/>
		);

		act( () => jest.advanceTimersByTime( 300 ) );
		expect( runPreviewMock ).toHaveBeenCalledTimes( 1 );
		expect( runPreviewMock ).toHaveBeenCalledWith( {
			source_type: 'api',
			source_config: { type: 'api', url: 'https://x' },
			filters: [],
			filter_logic: 'AND',
			mapping: { title_source: 'title', title: 'post_title' },
			entity_type: 'post',
			limit: 3,
		} );
		runPreviewMock.mockClear();

		rerender(
			<MappingStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [] }
				filterLogic="AND"
				destinationType="post"
				postType="post"
				taxonomy=""
				mapping={ { title_source: 'title', title: 'post_content' } }
				updateMapping={ jest.fn() }
			/>
		);

		act( () => jest.advanceTimersByTime( 200 ) );
		expect( runPreviewMock ).not.toHaveBeenCalled();
		act( () => jest.advanceTimersByTime( 200 ) );
		expect( runPreviewMock ).toHaveBeenCalledTimes( 1 );

		jest.useRealTimers();
	} );

	it( 'does not fire the preview call when mapping is empty', () => {
		jest.useFakeTimers();
		useSourceFields.mockReturnValue( {
			fields: [ 'title' ],
			isLoading: false,
			error: null,
		} );
		render(
			<MappingStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [] }
				filterLogic="AND"
				destinationType="post"
				postType="post"
				taxonomy=""
				mapping={ {} }
				updateMapping={ jest.fn() }
			/>
		);
		act( () => jest.advanceTimersByTime( 500 ) );
		expect( runPreviewMock ).not.toHaveBeenCalled();
		jest.useRealTimers();
	} );

	it( 'title source picker change is emitted through updateMapping', () => {
		useSourceFields.mockReturnValue( {
			fields: [ 'id', 'title' ],
			isLoading: false,
			error: null,
		} );
		const updateMapping = jest.fn();
		renderIt( { updateMapping } );

		fireEvent.change( screen.getByLabelText( /title source/i ), {
			target: { value: 'title' },
		} );
		expect( updateMapping ).toHaveBeenCalledWith(
			expect.objectContaining( { title_source: 'title' } )
		);
	} );

	it( 'keeps every reserved key when a mapping rule changes', () => {
		useSourceFields.mockReturnValue( {
			fields: [ 'sku' ],
			isLoading: false,
			error: null,
		} );
		const updateMapping = jest.fn();
		const mapping = {
			title_source: 'name',
			content_template: '{{body}}',
			unique_fields: [ 'sku' ],
			filters: [
				{ field: 'category', operator: 'is', value: 'Lighting' },
			],
			filter_logic: 'AND',
			post_type: 'post',
			unique_field: 'sku',
			importer_id: 'imp-1',
			sku: { field: 'meta:sku' },
		};

		renderIt( { mapping, updateMapping } );

		fireEvent.click(
			screen.getByRole( 'button', { name: /^add mapping$/i } )
		);

		expect( updateMapping ).toHaveBeenCalled();
		const next = updateMapping.mock.calls.at( -1 )[ 0 ];
		expect( next.filters ).toEqual( mapping.filters );
		expect( next.filter_logic ).toBe( 'AND' );
		expect( next.post_type ).toBe( 'post' );
		expect( next.unique_field ).toBe( 'sku' );
		expect( next.importer_id ).toBe( 'imp-1' );
		expect( next.title_source ).toBe( 'name' );
		expect( next.content_template ).toBe( '{{body}}' );
		expect( next.unique_fields ).toEqual( [ 'sku' ] );
	} );

	it( 'the suggest button is disabled with the Settings hint when AI is off', () => {
		window.fluxImporterMain = { aiConfigured: false };
		renderIt();
		expect(
			screen.getByRole( 'button', { name: 'Suggest mappings' } )
		).toBeDisabled();
		expect(
			screen.getByText( /Connect a provider under Settings/ )
		).toBeInTheDocument();
	} );

	it( 'the suggest button is enabled for the real wp_localize_script() value', () => {
		window.fluxImporterMain = { aiConfigured: '1' };
		renderIt();
		expect(
			screen.getByRole( 'button', { name: 'Suggest mappings' } )
		).not.toBeDisabled();
		expect(
			screen.queryByText( /Connect a provider under Settings/ )
		).not.toBeInTheDocument();
	} );

	it( 'a suggestion fills an empty step', async () => {
		useSourceFields.mockReturnValue( {
			fields: [ 'sku' ],
			records: [ { sku: 'ABC' } ],
			isLoading: false,
			error: null,
		} );
		suggestMock.mockResolvedValue( {
			title_source: 'name',
			content_template: '',
			mappings: [
				{ source: 'sku', destination: 'meta_sku', transform: '' },
			],
			unique_fields: [ 'sku' ],
			confidence: 0.9,
			reasoning: 'r',
			dropped: [],
		} );
		const updateMapping = jest.fn();
		renderIt( { updateMapping } );

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Suggest mappings' } )
			);
		} );

		expect( suggestMock ).toHaveBeenCalledWith( {
			sample_records: [ { sku: 'ABC' } ],
			source_fields: [ 'sku' ],
			entity_type: 'post',
			post_type: 'post',
			taxonomy: '',
		} );
		expect( updateMapping ).toHaveBeenCalledWith( {
			title_source: 'name',
			unique_fields: [ 'sku' ],
			sku: { field: 'meta_sku' },
		} );
	} );

	it( 'asks before replacing existing rules', async () => {
		useSourceFields.mockReturnValue( {
			fields: [ 'sku' ],
			records: [],
			isLoading: false,
			error: null,
		} );
		suggestMock.mockResolvedValue( {
			mappings: [],
			dropped: [],
			confidence: 0.5,
			reasoning: '',
		} );
		const updateMapping = jest.fn();
		renderIt( {
			mapping: { sku: { field: 'meta_sku' } },
			updateMapping,
		} );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Suggest mappings' } )
		);
		expect(
			screen.getByText( 'Replace the current mappings?' )
		).toBeInTheDocument();
		expect( suggestMock ).not.toHaveBeenCalled();

		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );
		expect( suggestMock ).not.toHaveBeenCalled();
		expect(
			screen.queryByText( 'Replace the current mappings?' )
		).not.toBeInTheDocument();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Suggest mappings' } )
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Replace' } )
			);
		} );
		expect( suggestMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'asks before replacing a title source even with no rules', async () => {
		useSourceFields.mockReturnValue( {
			fields: [ 'sku' ],
			records: [],
			isLoading: false,
			error: null,
		} );
		suggestMock.mockResolvedValue( {
			mappings: [],
			dropped: [],
			confidence: 0.5,
			reasoning: '',
		} );
		const updateMapping = jest.fn();
		renderIt( {
			mapping: { title_source: 'name' },
			updateMapping,
		} );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Suggest mappings' } )
		);
		expect(
			screen.getByText( 'Replace the current mappings?' )
		).toBeInTheDocument();
		expect( suggestMock ).not.toHaveBeenCalled();

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Replace' } )
			);
		} );
		expect( suggestMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'a 409 shows the message and a link to Settings', () => {
		useSuggestMappings.mockReturnValue( {
			suggest: suggestMock,
			isLoading: false,
			result: null,
			error: {
				status: 409,
				message: 'Connect an AI provider under Settings → AI first.',
			},
			reset: jest.fn(),
		} );
		renderIt();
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

	it( 'the summary renders the confidence chip', () => {
		useSuggestMappings.mockReturnValue( {
			suggest: suggestMock,
			isLoading: false,
			result: { confidence: 0.82, reasoning: 'r', dropped: [] },
			error: null,
			reset: jest.fn(),
		} );
		renderIt();
		expect(
			screen.getByText( 'High confidence (82%)' )
		).toBeInTheDocument();
	} );

	it( 'does not apply an empty successful answer and says so', async () => {
		suggestMock.mockResolvedValue( {
			mappings: [],
			unique_fields: [],
			title_source: '',
			content_template: '',
			confidence: 0.2,
			reasoning: '',
			dropped: [],
		} );
		const updateMapping = jest.fn();
		renderIt( {
			mapping: { sku: { field: 'meta_sku' } },
			updateMapping,
		} );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Suggest mappings' } )
		);
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Replace' } )
			);
		} );

		expect( updateMapping ).not.toHaveBeenCalled();
		expect(
			screen.getByText( 'The suggestion had nothing to apply.' )
		).toBeInTheDocument();
	} );

	it( 'resets the suggestion summary when a rule is hand-edited', () => {
		const resetMock = jest.fn();
		useSuggestMappings.mockReturnValue( {
			suggest: suggestMock,
			isLoading: false,
			result: { confidence: 0.82, reasoning: 'r', dropped: [] },
			error: null,
			reset: resetMock,
		} );
		renderIt();

		expect(
			screen.getByText( 'High confidence (82%)' )
		).toBeInTheDocument();

		fireEvent.click(
			screen.getByRole( 'button', { name: /^add mapping$/i } )
		);

		expect( resetMock ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'resets a stale suggestion error when a rule is hand-edited', () => {
		const resetMock = jest.fn();
		useSuggestMappings.mockReturnValue( {
			suggest: suggestMock,
			isLoading: false,
			result: null,
			error: {
				status: 409,
				message: 'Connect an AI provider under Settings → AI first.',
			},
			reset: resetMock,
		} );
		renderIt();

		fireEvent.click(
			screen.getByRole( 'button', { name: /^add mapping$/i } )
		);

		expect( resetMock ).toHaveBeenCalledTimes( 1 );
	} );
} );
