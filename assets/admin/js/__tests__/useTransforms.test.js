jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
	},
} ) );

import { renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useTransforms } from '../shared/useTransforms.js';

describe( 'useTransforms', () => {
	beforeEach( () => {
		restClient.get.mockReset();
	} );

	it( 'GETs /transforms and stores the list', async () => {
		restClient.get.mockResolvedValue( [ 'trim', 'lowercase' ] );
		const { result } = renderHook( () => useTransforms() );
		await waitFor( () =>
			expect( result.current.transforms ).toEqual( [
				'trim',
				'lowercase',
			] )
		);
		expect( restClient.get ).toHaveBeenCalledWith( 'transforms' );
		expect( result.current.error ).toBeNull();
	} );

	it( 'starts loading and finishes with isLoading false', async () => {
		restClient.get.mockResolvedValue( [] );
		const { result } = renderHook( () => useTransforms() );
		expect( result.current.isLoading ).toBe( true );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
	} );

	it( 'exposes error on failure', async () => {
		restClient.get.mockRejectedValue( {
			code: 'boom',
			message: 'server down',
			status: 500,
		} );
		const { result } = renderHook( () => useTransforms() );
		await waitFor( () => expect( result.current.error ).not.toBeNull() );
		expect( result.current.transforms ).toEqual( [] );
	} );

	it( 'falls back to [] when response is not an array', async () => {
		restClient.get.mockResolvedValue( { not: 'an-array' } );
		const { result } = renderHook( () => useTransforms() );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.transforms ).toEqual( [] );
	} );
} );
