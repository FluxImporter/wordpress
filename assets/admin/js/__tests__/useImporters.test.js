jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
		delete: jest.fn(),
	},
} ) );

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useImporters } from '../shared/useImporters.js';

describe( 'useImporters', () => {
	beforeEach( () => {
		restClient.get.mockReset();
		restClient.delete.mockReset();
	} );

	it( 'loads importers on mount', async () => {
		restClient.get.mockResolvedValue( [ { id: 'a', name: 'A' } ] );
		const { result } = renderHook( () => useImporters() );

		expect( result.current.isLoading ).toBe( true );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.importers ).toEqual( [
			{ id: 'a', name: 'A' },
		] );
		expect( result.current.error ).toBeNull();
	} );

	it( 'exposes error and empty list when load fails', async () => {
		restClient.get.mockRejectedValue( {
			code: 'fail',
			message: 'nope',
			status: 500,
		} );
		const { result } = renderHook( () => useImporters() );

		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.importers ).toEqual( [] );
		expect( result.current.error ).toEqual( {
			code: 'fail',
			message: 'nope',
			status: 500,
		} );
	} );

	it( 'optimistically removes on delete and confirms on success', async () => {
		restClient.get.mockResolvedValue( [ { id: 'a' }, { id: 'b' } ] );
		restClient.delete.mockResolvedValue( { deleted: true } );
		const { result } = renderHook( () => useImporters() );

		await waitFor( () =>
			expect( result.current.importers.length ).toBe( 2 )
		);

		await act( async () => {
			await result.current.deleteImporter( 'a' );
		} );

		expect( result.current.importers ).toEqual( [ { id: 'b' } ] );
		expect( restClient.delete ).toHaveBeenCalledWith( 'importers/a' );
	} );

	it( 'rolls back on delete failure', async () => {
		restClient.get.mockResolvedValue( [ { id: 'a' }, { id: 'b' } ] );
		restClient.delete.mockRejectedValue( {
			code: 'fail',
			message: 'no',
			status: 500,
		} );
		const { result } = renderHook( () => useImporters() );

		await waitFor( () =>
			expect( result.current.importers.length ).toBe( 2 )
		);

		await act( async () => {
			try {
				await result.current.deleteImporter( 'a' );
			} catch ( e ) {
				// expected
			}
		} );

		expect( result.current.importers ).toEqual( [
			{ id: 'a' },
			{ id: 'b' },
		] );
	} );

	it( 'refetch re-runs the GET', async () => {
		restClient.get.mockResolvedValue( [ { id: 'a' } ] );
		const { result } = renderHook( () => useImporters() );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );

		restClient.get.mockResolvedValue( [ { id: 'a' }, { id: 'c' } ] );
		await act( async () => {
			await result.current.refetch();
		} );
		expect( result.current.importers ).toEqual( [
			{ id: 'a' },
			{ id: 'c' },
		] );
	} );
} );
