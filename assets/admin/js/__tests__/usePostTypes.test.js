jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
	},
} ) );

import { renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { usePostTypes } from '../shared/usePostTypes.js';

describe( 'usePostTypes', () => {
	beforeEach( () => {
		restClient.get.mockReset();
	} );

	it( 'loads post types on mount', async () => {
		restClient.get.mockResolvedValue( [
			{ slug: 'post', label: 'Posts', hierarchical: false },
			{ slug: 'page', label: 'Pages', hierarchical: true },
		] );
		const { result } = renderHook( () => usePostTypes() );

		expect( result.current.isLoading ).toBe( true );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.postTypes ).toEqual( [
			{ slug: 'post', label: 'Posts', hierarchical: false },
			{ slug: 'page', label: 'Pages', hierarchical: true },
		] );
		expect( result.current.error ).toBeNull();
		expect( restClient.get ).toHaveBeenCalledWith(
			'destinations/post-types'
		);
	} );

	it( 'exposes error and empty list on failure', async () => {
		restClient.get.mockRejectedValue( {
			code: 'rest_forbidden',
			message: 'nope',
			status: 403,
		} );
		const { result } = renderHook( () => usePostTypes() );

		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.postTypes ).toEqual( [] );
		expect( result.current.error ).toEqual( {
			code: 'rest_forbidden',
			message: 'nope',
			status: 403,
		} );
	} );
} );
