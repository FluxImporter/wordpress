jest.mock( '../shared/usePreviewRecords.js', () => ( {
	__esModule: true,
	usePreviewRecords: jest.fn(),
} ) );
jest.mock( '../shared/useFilterRecords.js', () => ( {
	__esModule: true,
	useFilterRecords: jest.fn(),
} ) );

import { render, screen, act } from '@testing-library/react';
import { usePreviewRecords } from '../shared/usePreviewRecords.js';
import { useFilterRecords } from '../shared/useFilterRecords.js';
import { FiltersStep } from '../create-import/steps/FiltersStep.jsx';

describe( 'FiltersStep', () => {
	let runPreviewMock;
	let runFilterMock;

	beforeEach( () => {
		runPreviewMock = jest.fn();
		runFilterMock = jest.fn();
		usePreviewRecords.mockReturnValue( {
			records: [],
			isLoading: false,
			error: null,
			run: runPreviewMock,
		} );
		useFilterRecords.mockReturnValue( {
			filtered: [],
			isLoading: false,
			error: null,
			run: runFilterMock,
		} );
	} );

	const renderIt = ( props = {} ) =>
		render(
			<FiltersStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [] }
				filterLogic="AND"
				updateFilters={ jest.fn() }
				setFilterLogic={ jest.fn() }
				{ ...props }
			/>
		);

	it( 'shows empty-state when sourceConfig.type is empty', () => {
		renderIt( { sourceConfig: { type: '' } } );
		expect(
			screen.getByText( /configure your source first/i )
		).toBeInTheDocument();
		expect( runPreviewMock ).not.toHaveBeenCalled();
	} );

	it( 'shows empty-state when sourceConfig.type is xml', () => {
		renderIt( { sourceConfig: { type: 'xml' } } );
		expect(
			screen.getByText( /configure your source first/i )
		).toBeInTheDocument();
		expect( runPreviewMock ).not.toHaveBeenCalled();
	} );

	it( 'shows empty-state when sourceConfig.type is csv', () => {
		renderIt( { sourceConfig: { type: 'csv' } } );
		expect(
			screen.getByText( /configure your source first/i )
		).toBeInTheDocument();
		expect( runPreviewMock ).not.toHaveBeenCalled();
	} );

	it( 'shows empty-state when api sourceConfig has no url', () => {
		renderIt( { sourceConfig: { type: 'api' } } );
		expect(
			screen.getByText( /configure your source first/i )
		).toBeInTheDocument();
		expect( runPreviewMock ).not.toHaveBeenCalled();
	} );

	it( 'shows empty-state when file sourceConfig has no file_id', () => {
		renderIt( { sourceConfig: { type: 'file' } } );
		expect(
			screen.getByText( /configure your source first/i )
		).toBeInTheDocument();
		expect( runPreviewMock ).not.toHaveBeenCalled();
	} );

	it( 'fetches a 25-record sample on mount when sourceConfig is runnable (api)', () => {
		renderIt( {
			sourceConfig: { type: 'api', url: 'https://x', method: 'GET' },
		} );
		expect( runPreviewMock ).toHaveBeenCalledTimes( 1 );
		expect( runPreviewMock ).toHaveBeenCalledWith( {
			type: 'api',
			config: { type: 'api', url: 'https://x', method: 'GET' },
			limit: 25,
		} );
	} );

	it( 'fetches a 25-record sample on mount when sourceConfig is runnable (file)', () => {
		renderIt( {
			sourceConfig: {
				type: 'file',
				file_id: 7,
				file_type: 'json',
			},
		} );
		expect( runPreviewMock ).toHaveBeenCalledTimes( 1 );
		expect( runPreviewMock ).toHaveBeenCalledWith( {
			type: 'file',
			config: { type: 'file', file_id: 7, file_type: 'json' },
			limit: 25,
		} );
	} );

	it( 'shows the editor + preview when sample is loaded', () => {
		usePreviewRecords.mockReturnValue( {
			records: [
				{ id: 1, status: 'published' },
				{ id: 2, status: 'draft' },
			],
			isLoading: false,
			error: null,
			run: runPreviewMock,
		} );
		renderIt();
		expect(
			screen.getByRole( 'button', { name: /^add rule$/i } )
		).toBeInTheDocument();
		expect( screen.getByLabelText( /match logic/i ) ).toBeInTheDocument();
		expect( screen.getByText( /add a rule to see/i ) ).toBeInTheDocument();
	} );

	it( 'shows the sample-fetch error in role=alert', () => {
		usePreviewRecords.mockReturnValue( {
			records: [],
			isLoading: false,
			error: { message: 'sample failed' },
			run: runPreviewMock,
		} );
		renderIt();
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			/sample failed/i
		);
	} );

	it( 'debounces filter-records calls 300ms after a rule change', () => {
		jest.useFakeTimers();
		usePreviewRecords.mockReturnValue( {
			records: [
				{ id: 1, status: 'published' },
				{ id: 2, status: 'draft' },
			],
			isLoading: false,
			error: null,
			run: runPreviewMock,
		} );
		const { rerender } = render(
			<FiltersStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [
					{ field: 'status', operator: 'equals', value: 'a' },
				] }
				filterLogic="AND"
				updateFilters={ jest.fn() }
				setFilterLogic={ jest.fn() }
			/>
		);

		// First render: filter-records called once after debounce settles.
		act( () => jest.advanceTimersByTime( 300 ) );
		expect( runFilterMock ).toHaveBeenCalledTimes( 1 );
		runFilterMock.mockClear();

		// Filter change: re-render with new filters; debounce again.
		rerender(
			<FiltersStep
				sourceConfig={ { type: 'api', url: 'https://x' } }
				filters={ [
					{ field: 'status', operator: 'equals', value: 'b' },
				] }
				filterLogic="AND"
				updateFilters={ jest.fn() }
				setFilterLogic={ jest.fn() }
			/>
		);
		// Within the debounce window, no call yet.
		act( () => jest.advanceTimersByTime( 200 ) );
		expect( runFilterMock ).not.toHaveBeenCalled();
		// Past the debounce window, call fires.
		act( () => jest.advanceTimersByTime( 200 ) );
		expect( runFilterMock ).toHaveBeenCalledTimes( 1 );
		expect( runFilterMock ).toHaveBeenCalledWith( {
			records: [
				{ id: 1, status: 'published' },
				{ id: 2, status: 'draft' },
			],
			filters: [ { field: 'status', operator: 'equals', value: 'b' } ],
			logic: 'AND',
		} );

		jest.useRealTimers();
	} );
} );
