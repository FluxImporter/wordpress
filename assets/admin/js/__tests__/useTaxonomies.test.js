jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
	},
} ) );

import { renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useTaxonomies } from '../shared/useTaxonomies.js';

describe( 'useTaxonomies', () => {
	beforeEach( () => {
		restClient.get.mockReset();
	} );

	it( 'loads taxonomies on mount', async () => {
		restClient.get.mockResolvedValue( [
			{
				slug: 'category',
				label: 'Categories',
				hierarchical: true,
				post_types: [ 'post' ],
			},
			{
				slug: 'post_tag',
				label: 'Tags',
				hierarchical: false,
				post_types: [ 'post' ],
			},
		] );
		const { result } = renderHook( () => useTaxonomies() );

		expect( result.current.isLoading ).toBe( true );
		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.taxonomies ).toEqual( [
			{
				slug: 'category',
				label: 'Categories',
				hierarchical: true,
				post_types: [ 'post' ],
			},
			{
				slug: 'post_tag',
				label: 'Tags',
				hierarchical: false,
				post_types: [ 'post' ],
			},
		] );
		expect( result.current.error ).toBeNull();
		expect( restClient.get ).toHaveBeenCalledWith(
			'destinations/taxonomies'
		);
	} );

	it( 'exposes error and empty list on failure', async () => {
		restClient.get.mockRejectedValue( {
			code: 'rest_forbidden',
			message: 'nope',
			status: 403,
		} );
		const { result } = renderHook( () => useTaxonomies() );

		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.taxonomies ).toEqual( [] );
		expect( result.current.error ).toEqual( {
			code: 'rest_forbidden',
			message: 'nope',
			status: 403,
		} );
	} );
} );
