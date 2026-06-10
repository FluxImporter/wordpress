jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useDetectRecordPath } from '../shared/useDetectRecordPath.js';

describe( 'useDetectRecordPath', () => {
	beforeEach( () => {
		restClient.post.mockReset();
	} );

	it( 'starts idle', () => {
		const { result } = renderHook( () => useDetectRecordPath() );
		expect( result.current.detected ).toBe( '' );
		expect( result.current.isDetecting ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'run() POSTs and stores the detected path string', async () => {
		restClient.post.mockResolvedValue( { path: 'products.product' } );
		const { result } = renderHook( () => useDetectRecordPath() );

		act( () => {
			result.current.run( {
				type: 'file',
				config: { file_id: 9 },
			} );
		} );

		await waitFor( () =>
			expect( result.current.isDetecting ).toBe( false )
		);

		expect( restClient.post ).toHaveBeenCalledWith( 'detect-record-path', {
			type: 'file',
			config: { file_id: 9 },
		} );
		expect( result.current.detected ).toBe( 'products.product' );
		expect( result.current.error ).toBeNull();
	} );

	it( 'tolerates a bare-string response shape', async () => {
		restClient.post.mockResolvedValue( 'data.items' );
		const { result } = renderHook( () => useDetectRecordPath() );

		await act( async () => {
			await result.current.run( {
				type: 'file',
				config: { file_id: 1 },
			} );
		} );

		expect( result.current.detected ).toBe( 'data.items' );
	} );

	it( 'leaves detected empty and stores error on failure', async () => {
		restClient.post.mockRejectedValue( {
			code: 'not_found',
			message: 'gone',
			status: 404,
		} );
		const { result } = renderHook( () => useDetectRecordPath() );

		await act( async () => {
			await result.current.run( {
				type: 'file',
				config: { file_id: 1 },
			} );
		} );

		expect( result.current.detected ).toBe( '' );
		expect( result.current.error ).toEqual( {
			code: 'not_found',
			message: 'gone',
			status: 404,
		} );
	} );
} );
