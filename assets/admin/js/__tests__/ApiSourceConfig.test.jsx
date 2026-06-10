jest.mock( '../shared/usePreviewRecords.js', () => ( {
	__esModule: true,
	usePreviewRecords: jest.fn(),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { usePreviewRecords } from '../shared/usePreviewRecords.js';
import { ApiSourceConfig } from '../create-import/components/ApiSourceConfig.jsx';

describe( 'ApiSourceConfig', () => {
	let runMock;

	beforeEach( () => {
		runMock = jest.fn();
		usePreviewRecords.mockReturnValue( {
			records: [],
			isLoading: false,
			error: null,
			run: runMock,
		} );
	} );

	const renderIt = ( sourceConfig, update = jest.fn() ) =>
		render(
			<ApiSourceConfig
				sourceConfig={ sourceConfig }
				updateSourceConfig={ update }
			/>
		);

	it( 'renders URL / method / body inputs prefilled from sourceConfig', () => {
		renderIt( {
			type: 'api',
			url: 'https://example.com',
			method: 'POST',
			body: '{"q":1}',
			headers: [],
		} );

		expect( screen.getByLabelText( /url/i ) ).toHaveValue(
			'https://example.com'
		);
		expect( screen.getByLabelText( /method/i ) ).toHaveValue( 'POST' );
		expect( screen.getByLabelText( /body/i ) ).toHaveValue( '{"q":1}' );
	} );

	it( 'typing URL fires updateSourceConfig({url})', () => {
		const update = jest.fn();
		renderIt( { type: 'api' }, update );

		fireEvent.change( screen.getByLabelText( /url/i ), {
			target: { value: 'https://x' },
		} );

		expect( update ).toHaveBeenCalledWith( { url: 'https://x' } );
	} );

	it( 'changing method fires updateSourceConfig({method})', () => {
		const update = jest.fn();
		renderIt( { type: 'api', method: 'GET' }, update );

		fireEvent.change( screen.getByLabelText( /method/i ), {
			target: { value: 'POST' },
		} );

		expect( update ).toHaveBeenCalledWith( { method: 'POST' } );
	} );

	it( 'body textarea is disabled when method is GET', () => {
		renderIt( { type: 'api', method: 'GET' } );
		expect( screen.getByLabelText( /body/i ) ).toBeDisabled();
	} );

	it( 'body textarea is enabled when method is POST', () => {
		renderIt( { type: 'api', method: 'POST' } );
		expect( screen.getByLabelText( /body/i ) ).not.toBeDisabled();
	} );

	it( 'editing headers fires updateSourceConfig({headers})', () => {
		const update = jest.fn();
		renderIt(
			{
				type: 'api',
				headers: [ { key: 'A', value: '1' } ],
			},
			update
		);

		fireEvent.click(
			screen.getByRole( 'button', { name: /add header/i } )
		);
		expect( update ).toHaveBeenCalledWith( {
			headers: [
				{ key: 'A', value: '1' },
				{ key: '', value: '' },
			],
		} );
	} );

	it( 'Test connection button calls run() with headers as record map', () => {
		renderIt( {
			type: 'api',
			url: 'https://x',
			method: 'GET',
			headers: [
				{ key: 'Authorization', value: 'Bearer abc' },
				{ key: '', value: '' },
				{ key: 'X-Trace', value: '42' },
			],
			body: '',
		} );

		fireEvent.click(
			screen.getByRole( 'button', { name: /test connection/i } )
		);

		expect( runMock ).toHaveBeenCalledWith( {
			type: 'api',
			config: {
				url: 'https://x',
				method: 'GET',
				headers: {
					Authorization: 'Bearer abc',
					'X-Trace': '42',
				},
				body: '',
			},
			limit: 3,
		} );
	} );

	it( 'Test connection button is disabled while preview is loading', () => {
		usePreviewRecords.mockReturnValue( {
			records: [],
			isLoading: true,
			error: null,
			run: runMock,
		} );
		renderIt( { type: 'api', url: 'https://x', method: 'GET' } );
		expect(
			screen.getByRole( 'button', { name: /test connection/i } )
		).toBeDisabled();
	} );

	it( 'renders the RecordPreview area with the hook state', () => {
		usePreviewRecords.mockReturnValue( {
			records: [ { id: 1, title: 'A' } ],
			isLoading: false,
			error: null,
			run: runMock,
		} );
		renderIt( { type: 'api', url: 'https://x', method: 'GET' } );

		fireEvent.click(
			screen.getByRole( 'button', { name: /test connection/i } )
		);
		expect( screen.getByText( /found 1 records/i ) ).toBeInTheDocument();
	} );
} );
