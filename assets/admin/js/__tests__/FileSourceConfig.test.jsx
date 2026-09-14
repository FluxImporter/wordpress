jest.mock( '../shared/useFileUpload.js', () => ( {
	__esModule: true,
	useFileUpload: jest.fn(),
} ) );
jest.mock( '../shared/usePreviewRecords.js', () => ( {
	__esModule: true,
	usePreviewRecords: jest.fn(),
} ) );
jest.mock( '../shared/useDetectRecordPath.js', () => ( {
	__esModule: true,
	useDetectRecordPath: jest.fn(),
} ) );
jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		delete: jest.fn(),
	},
} ) );

import {
	render,
	screen,
	fireEvent,
	act,
	waitFor,
} from '@testing-library/react';
import { useFileUpload } from '../shared/useFileUpload.js';
import { usePreviewRecords } from '../shared/usePreviewRecords.js';
import { useDetectRecordPath } from '../shared/useDetectRecordPath.js';
import { restClient } from '../shared/restClient.js';
import { FileSourceConfig } from '../create-import/components/FileSourceConfig.jsx';

describe( 'FileSourceConfig', () => {
	let uploadMock;
	let resetMock;
	let runPreviewMock;
	let runDetectMock;

	beforeEach( () => {
		uploadMock = jest.fn();
		resetMock = jest.fn();
		runPreviewMock = jest.fn();
		runDetectMock = jest.fn();
		restClient.delete.mockReset();

		useFileUpload.mockReturnValue( {
			result: null,
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		usePreviewRecords.mockReturnValue( {
			records: [],
			isLoading: false,
			error: null,
			run: runPreviewMock,
		} );
		useDetectRecordPath.mockReturnValue( {
			detected: '',
			isDetecting: false,
			error: null,
			run: runDetectMock,
		} );
	} );

	const renderIt = ( sourceConfig = { type: 'file' }, update = jest.fn() ) =>
		render(
			<FileSourceConfig
				sourceConfig={ sourceConfig }
				updateSourceConfig={ update }
			/>
		);

	it( 'renders the dropzone when no file uploaded', () => {
		renderIt();
		expect( screen.getByText( /drag a file/i ) ).toBeInTheDocument();
	} );

	it( 'selecting a file via input invokes upload()', async () => {
		renderIt();
		const file = new File( [ '{}' ], 'data.json', {
			type: 'application/json',
		} );
		const input = screen.getByLabelText( /upload file/i );
		await act( async () => {
			fireEvent.change( input, { target: { files: [ file ] } } );
		} );
		expect( uploadMock ).toHaveBeenCalledWith( file );
	} );

	it( 'after upload resolves, updateSourceConfig stores file_id + file_type', async () => {
		const update = jest.fn();
		useFileUpload.mockReturnValue( {
			result: {
				id: 42,
				name: 'data.json',
				type: 'application/json',
				size: 12,
			},
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );

		renderIt( { type: 'file' }, update );

		await waitFor( () =>
			expect( update ).toHaveBeenCalledWith( {
				file_id: 42,
				file_type: 'json',
			} )
		);
	} );

	it( 'after upload resolves, useDetectRecordPath.run fires', async () => {
		useFileUpload.mockReturnValue( {
			result: {
				id: 42,
				name: 'data.xml',
				type: 'application/xml',
				size: 12,
			},
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );

		renderIt( { type: 'file' } );

		await waitFor( () =>
			expect( runDetectMock ).toHaveBeenCalledWith( {
				type: 'file',
				config: { file_id: 42, file_type: 'xml' },
			} )
		);
	} );

	it( 'when detect resolves, updateSourceConfig stores element_path (xml)', async () => {
		const update = jest.fn();
		useFileUpload.mockReturnValue( {
			result: { id: 1, name: 'a.xml', type: 'application/xml', size: 1 },
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		useDetectRecordPath.mockReturnValue( {
			detected: 'product',
			isDetecting: false,
			error: null,
			run: runDetectMock,
		} );

		renderIt( { type: 'file', file_id: 1, file_type: 'xml' }, update );

		await waitFor( () =>
			expect( update ).toHaveBeenCalledWith(
				{ element_path: 'product' },
				{ autoDetected: true }
			)
		);
	} );

	it( 'when detect resolves, updateSourceConfig stores data_path (json)', async () => {
		const update = jest.fn();
		useFileUpload.mockReturnValue( {
			result: {
				id: 1,
				name: 'a.json',
				type: 'application/json',
				size: 1,
			},
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		useDetectRecordPath.mockReturnValue( {
			detected: 'data.items',
			isDetecting: false,
			error: null,
			run: runDetectMock,
		} );

		renderIt( { type: 'file', file_id: 1, file_type: 'json' }, update );

		await waitFor( () =>
			expect( update ).toHaveBeenCalledWith(
				{ data_path: 'data.items' },
				{ autoDetected: true }
			)
		);
	} );

	it( 'shows the file summary card when sourceConfig.file_id is set', () => {
		useFileUpload.mockReturnValue( {
			result: {
				id: 42,
				name: 'data.json',
				type: 'application/json',
				size: 1234,
			},
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		renderIt( { type: 'file', file_id: 42, file_type: 'json' } );

		expect( screen.getByText( 'data.json' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: /^remove$/i } )
		).toBeInTheDocument();
	} );

	it( 'Remove button DELETEs the file and clears sourceConfig keys', async () => {
		const update = jest.fn();
		restClient.delete.mockResolvedValue( { success: true } );
		useFileUpload.mockReturnValue( {
			result: {
				id: 42,
				name: 'data.json',
				type: 'application/json',
				size: 1,
			},
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		renderIt(
			{
				type: 'file',
				file_id: 42,
				file_type: 'json',
				data_path: 'x',
			},
			update
		);

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: /^remove$/i } )
			);
		} );

		expect( restClient.delete ).toHaveBeenCalledWith( 'files/42' );
		expect( resetMock ).toHaveBeenCalled();
		expect( update ).toHaveBeenCalledWith( {
			file_id: undefined,
			file_type: undefined,
			data_path: undefined,
			element_path: undefined,
			delimiter: undefined,
			enclosure: undefined,
			has_header: undefined,
		} );
	} );

	it( 'Preview button calls usePreviewRecords.run with file config', () => {
		useFileUpload.mockReturnValue( {
			result: {
				id: 42,
				name: 'data.json',
				type: 'application/json',
				size: 1,
			},
			isUploading: false,
			error: null,
			upload: uploadMock,
			reset: resetMock,
		} );
		renderIt( {
			type: 'file',
			file_id: 42,
			file_type: 'json',
			data_path: 'data.items',
		} );

		fireEvent.click( screen.getByRole( 'button', { name: /^preview$/i } ) );

		expect( runPreviewMock ).toHaveBeenCalledWith( {
			type: 'file',
			config: {
				type: 'file',
				file_id: 42,
				file_type: 'json',
				data_path: 'data.items',
			},
			limit: 3,
		} );
	} );

	it( 'shows the CSV options once a CSV file is attached', () => {
		renderIt( { type: 'file', file_id: 7, file_type: 'csv' } );

		expect( screen.getByLabelText( 'Delimiter' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'Enclosure' ) ).toBeInTheDocument();
		expect(
			screen.getByLabelText( 'First row is a header row' )
		).toBeInTheDocument();
	} );

	it( 'hides the CSV options for a JSON file', () => {
		renderIt( { type: 'file', file_id: 7, file_type: 'json' } );

		expect(
			screen.queryByLabelText( 'Delimiter' )
		).not.toBeInTheDocument();
		expect(
			screen.queryByLabelText( 'First row is a header row' )
		).not.toBeInTheDocument();
	} );

	it( 'shows the CSV defaults CsvSource applies when nothing is stored', () => {
		renderIt( { type: 'file', file_id: 7, file_type: 'csv' } );

		expect( screen.getByLabelText( 'Delimiter' ) ).toHaveValue( ',' );
		expect( screen.getByLabelText( 'Enclosure' ) ).toHaveValue( '"' );
		expect(
			screen.getByLabelText( 'First row is a header row' )
		).toBeChecked();
	} );

	it( 'writes a changed delimiter into the source config', () => {
		const update = jest.fn();
		renderIt( { type: 'file', file_id: 7, file_type: 'csv' }, update );

		fireEvent.change( screen.getByLabelText( 'Delimiter' ), {
			target: { value: ';' },
		} );

		expect( update ).toHaveBeenCalledWith( { delimiter: ';' } );
	} );

	it( 'writes has_header false when the header box is unchecked', () => {
		const update = jest.fn();
		renderIt( { type: 'file', file_id: 7, file_type: 'csv' }, update );

		fireEvent.click( screen.getByLabelText( 'First row is a header row' ) );

		expect( update ).toHaveBeenCalledWith( { has_header: false } );
	} );

	it( 'renders a stored has_header false as an unchecked box', () => {
		renderIt( {
			type: 'file',
			file_id: 7,
			file_type: 'csv',
			has_header: false,
			delimiter: ';',
		} );

		expect(
			screen.getByLabelText( 'First row is a header row' )
		).not.toBeChecked();
		expect( screen.getByLabelText( 'Delimiter' ) ).toHaveValue( ';' );
	} );

	it( 'shows upload error in alert', () => {
		useFileUpload.mockReturnValue( {
			result: null,
			isUploading: false,
			error: { message: 'too big' },
			upload: uploadMock,
			reset: resetMock,
		} );
		renderIt();
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /too big/i );
	} );
} );
