jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		postMultipart: jest.fn(),
		delete: jest.fn(),
	},
} ) );

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useFileUpload } from '../shared/useFileUpload.js';

describe( 'useFileUpload', () => {
	beforeEach( () => {
		restClient.postMultipart.mockReset();
		restClient.delete.mockReset();
	} );

	it( 'starts idle', () => {
		const { result } = renderHook( () => useFileUpload() );
		expect( result.current.result ).toBeNull();
		expect( result.current.isUploading ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'upload() POSTs multipart and stores the result', async () => {
		restClient.postMultipart.mockResolvedValue( {
			id: 42,
			name: 'data.json',
			type: 'application/json',
			size: 12,
		} );
		const { result } = renderHook( () => useFileUpload() );
		const file = new File( [ '{}' ], 'data.json', {
			type: 'application/json',
		} );

		act( () => {
			result.current.upload( file );
		} );
		expect( result.current.isUploading ).toBe( true );

		await waitFor( () =>
			expect( result.current.isUploading ).toBe( false )
		);

		expect( restClient.postMultipart ).toHaveBeenCalledTimes( 1 );
		const [ path, fd ] = restClient.postMultipart.mock.calls[ 0 ];
		expect( path ).toBe( 'files' );
		expect( fd ).toBeInstanceOf( FormData );
		expect( fd.get( 'file' ) ).toBe( file );

		expect( result.current.result ).toEqual( {
			id: 42,
			name: 'data.json',
			type: 'application/json',
			size: 12,
		} );
		expect( result.current.error ).toBeNull();
	} );

	it( 'exposes error and null result on failure', async () => {
		restClient.postMultipart.mockRejectedValue( {
			code: 'invalid_type',
			message: 'nope',
			status: 400,
		} );
		const { result } = renderHook( () => useFileUpload() );
		const file = new File( [ 'x' ], 'bad.txt', { type: 'text/plain' } );

		await act( async () => {
			await result.current.upload( file );
		} );

		expect( result.current.error ).toEqual( {
			code: 'invalid_type',
			message: 'nope',
			status: 400,
		} );
		expect( result.current.result ).toBeNull();
	} );

	it( 'reset() clears result and error', async () => {
		restClient.postMultipart.mockResolvedValue( {
			id: 1,
			name: 'a',
			type: 'application/json',
			size: 1,
		} );
		const { result } = renderHook( () => useFileUpload() );
		const file = new File( [ 'x' ], 'a', { type: 'application/json' } );

		await act( async () => {
			await result.current.upload( file );
		} );
		expect( result.current.result ).not.toBeNull();

		act( () => {
			result.current.reset();
		} );

		expect( result.current.result ).toBeNull();
		expect( result.current.error ).toBeNull();
	} );
} );
