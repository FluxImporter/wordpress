jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useFilterRecords } from '../shared/useFilterRecords.js';

describe( 'useFilterRecords', () => {
	beforeEach( () => {
		restClient.post.mockReset();
	} );

	it( 'starts idle with empty filtered list', () => {
		const { result } = renderHook( () => useFilterRecords() );
		expect( result.current.filtered ).toEqual( [] );
		expect( result.current.isLoading ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'run() POSTs to filter-records and stores the filtered list', async () => {
		restClient.post.mockResolvedValue( [ { id: 1, status: 'published' } ] );
		const { result } = renderHook( () => useFilterRecords() );

		act( () => {
			result.current.run( {
				records: [
					{ id: 1, status: 'published' },
					{ id: 2, status: 'draft' },
				],
				filters: [
					{ field: 'status', operator: 'equals', value: 'published' },
				],
				logic: 'AND',
			} );
		} );

		expect( result.current.isLoading ).toBe( true );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );

		expect( restClient.post ).toHaveBeenCalledWith( 'filter-records', {
			records: [
				{ id: 1, status: 'published' },
				{ id: 2, status: 'draft' },
			],
			filters: [
				{ field: 'status', operator: 'equals', value: 'published' },
			],
			logic: 'AND',
		} );
		expect( result.current.filtered ).toEqual( [
			{ id: 1, status: 'published' },
		] );
		expect( result.current.error ).toBeNull();
	} );

	it( 'tolerates a non-array response by falling back to []', async () => {
		restClient.post.mockResolvedValue( null );
		const { result } = renderHook( () => useFilterRecords() );

		await act( async () => {
			await result.current.run( {
				records: [],
				filters: [],
				logic: 'AND',
			} );
		} );

		expect( result.current.filtered ).toEqual( [] );
	} );

	it( 'exposes error and empty filtered list on failure', async () => {
		restClient.post.mockRejectedValue( {
			code: 'invalid_filters',
			message: 'bad',
			status: 422,
		} );
		const { result } = renderHook( () => useFilterRecords() );

		await act( async () => {
			await result.current.run( {
				records: [ { id: 1 } ],
				filters: [
					{ field: 'status', operator: 'equals', value: 'x' },
				],
				logic: 'AND',
			} );
		} );

		expect( result.current.filtered ).toEqual( [] );
		expect( result.current.error ).toEqual( {
			code: 'invalid_filters',
			message: 'bad',
			status: 422,
		} );
	} );
} );
