jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, act, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useMappingPreview } from '../shared/useMappingPreview.js';

describe( 'useMappingPreview', () => {
	beforeEach( () => {
		restClient.post.mockReset();
	} );

	it( 'starts idle with empty preview', () => {
		const { result } = renderHook( () => useMappingPreview() );
		expect( result.current.preview ).toEqual( [] );
		expect( result.current.isLoading ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'run() POSTs to preview-mapping with the full payload', async () => {
		restClient.post.mockResolvedValue( [
			{ record: { a: 1 }, mapped: { core: { post_title: 'x' } } },
		] );
		const { result } = renderHook( () => useMappingPreview() );

		await act( async () => {
			await result.current.run( {
				source_type: 'api',
				source_config: { type: 'api', url: 'https://x' },
				filters: [],
				filter_logic: 'AND',
				mapping: { title_source: 'a', a: 'post_title' },
				entity_type: 'post',
				limit: 3,
			} );
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'preview-mapping', {
			source_type: 'api',
			source_config: { type: 'api', url: 'https://x' },
			filters: [],
			filter_logic: 'AND',
			mapping: { title_source: 'a', a: 'post_title' },
			entity_type: 'post',
			limit: 3,
		} );
		expect( result.current.preview ).toEqual( [
			{ record: { a: 1 }, mapped: { core: { post_title: 'x' } } },
		] );
	} );

	it( 'sets isLoading during the call', async () => {
		let resolveFn;
		restClient.post.mockReturnValue(
			new Promise( ( res ) => {
				resolveFn = res;
			} )
		);
		const { result } = renderHook( () => useMappingPreview() );
		act( () => {
			result.current.run( {} );
		} );
		expect( result.current.isLoading ).toBe( true );
		await act( async () => {
			resolveFn( [] );
		} );
		expect( result.current.isLoading ).toBe( false );
	} );

	it( 'idempotent run(): newest call wins', async () => {
		let resolveFirst;
		let resolveSecond;
		restClient.post
			.mockReturnValueOnce(
				new Promise( ( res ) => {
					resolveFirst = res;
				} )
			)
			.mockReturnValueOnce(
				new Promise( ( res ) => {
					resolveSecond = res;
				} )
			);
		const { result } = renderHook( () => useMappingPreview() );

		act( () => {
			result.current.run( { seq: 1 } );
		} );
		act( () => {
			result.current.run( { seq: 2 } );
		} );
		await act( async () => {
			resolveSecond( [ { record: { seq: 2 }, mapped: {} } ] );
		} );
		await act( async () => {
			resolveFirst( [ { record: { seq: 1 }, mapped: {} } ] );
		} );

		await waitFor( () =>
			expect( result.current.preview ).toEqual( [
				{ record: { seq: 2 }, mapped: {} },
			] )
		);
	} );

	it( 'exposes error and clears preview on failure', async () => {
		restClient.post.mockRejectedValue( {
			code: 'boom',
			message: 'server down',
			status: 500,
		} );
		const { result } = renderHook( () => useMappingPreview() );
		await act( async () => {
			await result.current.run( {} );
		} );
		expect( result.current.error ).not.toBeNull();
		expect( result.current.preview ).toEqual( [] );
	} );

	it( 'falls back to [] when response is not an array', async () => {
		restClient.post.mockResolvedValue( null );
		const { result } = renderHook( () => useMappingPreview() );
		await act( async () => {
			await result.current.run( {} );
		} );
		expect( result.current.preview ).toEqual( [] );
	} );
} );
