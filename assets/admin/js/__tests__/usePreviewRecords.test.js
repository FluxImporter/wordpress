jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { usePreviewRecords } from '../shared/usePreviewRecords.js';

describe( 'usePreviewRecords', () => {
	beforeEach( () => {
		restClient.post.mockReset();
	} );

	it( 'starts idle with empty records', () => {
		const { result } = renderHook( () => usePreviewRecords() );
		expect( result.current.records ).toEqual( [] );
		expect( result.current.isLoading ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'run() POSTs to preview-records and populates records', async () => {
		restClient.post.mockResolvedValue( {
			records: [
				{ id: 1, title: 'A' },
				{ id: 2, title: 'B' },
			],
		} );
		const { result } = renderHook( () => usePreviewRecords() );

		act( () => {
			result.current.run( {
				type: 'api',
				config: { url: 'https://x' },
				limit: 3,
			} );
		} );

		expect( result.current.isLoading ).toBe( true );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );

		expect( restClient.post ).toHaveBeenCalledWith( 'preview-records', {
			type: 'api',
			config: { url: 'https://x' },
			limit: 3,
		} );
		expect( result.current.records ).toEqual( [
			{ id: 1, title: 'A' },
			{ id: 2, title: 'B' },
		] );
		expect( result.current.error ).toBeNull();
	} );

	it( 'accepts a plain array response shape', async () => {
		restClient.post.mockResolvedValue( [ { id: 1 } ] );
		const { result } = renderHook( () => usePreviewRecords() );

		await act( async () => {
			await result.current.run( {
				type: 'file',
				config: { file_id: 9 },
				limit: 3,
			} );
		} );

		expect( result.current.records ).toEqual( [ { id: 1 } ] );
	} );

	it( 'exposes error and empty records on failure', async () => {
		restClient.post.mockRejectedValue( {
			code: 'bad_url',
			message: 'nope',
			status: 400,
		} );
		const { result } = renderHook( () => usePreviewRecords() );

		await act( async () => {
			await result.current.run( {
				type: 'api',
				config: { url: 'bad' },
				limit: 3,
			} );
		} );

		expect( result.current.records ).toEqual( [] );
		expect( result.current.error ).toEqual( {
			code: 'bad_url',
			message: 'nope',
			status: 400,
		} );
	} );
} );
