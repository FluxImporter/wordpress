jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useSourceFields } from '../shared/useSourceFields.js';

describe( 'useSourceFields', () => {
	beforeEach( () => {
		restClient.post.mockReset();
	} );

	it( 'starts with empty fields and no error', () => {
		restClient.post.mockResolvedValue( [] );
		const { result } = renderHook( () =>
			useSourceFields( { type: '' }, [], 'AND' )
		);
		expect( result.current.fields ).toEqual( [] );
		expect( result.current.error ).toBeNull();
	} );

	it( 'does not fetch when sourceConfig has no type', async () => {
		renderHook( () => useSourceFields( { type: '' }, [], 'AND' ) );
		expect( restClient.post ).not.toHaveBeenCalled();
	} );

	it( 'POSTs preview-records with limit=25 when sourceConfig is runnable', async () => {
		restClient.post.mockResolvedValue( [ { id: 1, title: 'a' } ] );
		renderHook( () =>
			useSourceFields( { type: 'api', url: 'https://x' }, [], 'AND' )
		);
		await waitFor( () =>
			expect( restClient.post ).toHaveBeenCalledWith( 'preview-records', {
				type: 'api',
				config: { type: 'api', url: 'https://x' },
				limit: 25,
				filters: [],
				filter_logic: 'AND',
			} )
		);
	} );

	it( 'flattens plain scalars to top-level keys', async () => {
		restClient.post.mockResolvedValue( [ { id: 1, name: 'a' } ] );
		const { result } = renderHook( () =>
			useSourceFields( { type: 'api', url: 'https://x' }, [], 'AND' )
		);
		await waitFor( () =>
			expect( result.current.fields ).toEqual( [ 'id', 'name' ] )
		);
	} );

	it( 'flattens nested objects with dot-joined paths', async () => {
		restClient.post.mockResolvedValue( [
			{ id: 1, author: { name: 'Ada', email: 'a@x' } },
		] );
		const { result } = renderHook( () =>
			useSourceFields( { type: 'api', url: 'https://x' }, [], 'AND' )
		);
		await waitFor( () =>
			expect( result.current.fields ).toEqual( [
				'author.email',
				'author.name',
				'id',
			] )
		);
	} );

	it( 'flattens list-of-scalars to a single parent key', async () => {
		restClient.post.mockResolvedValue( [ { id: 1, tags: [ 'a', 'b' ] } ] );
		const { result } = renderHook( () =>
			useSourceFields( { type: 'api', url: 'https://x' }, [], 'AND' )
		);
		await waitFor( () =>
			expect( result.current.fields ).toEqual( [ 'id', 'tags' ] )
		);
	} );

	it( 'flattens list-of-objects with []. syntax', async () => {
		restClient.post.mockResolvedValue( [
			{
				id: 1,
				items: [
					{ sku: 'A', qty: 1 },
					{ sku: 'B', qty: 2 },
				],
			},
		] );
		const { result } = renderHook( () =>
			useSourceFields( { type: 'api', url: 'https://x' }, [], 'AND' )
		);
		await waitFor( () =>
			expect( result.current.fields ).toEqual( [
				'id',
				'items[].qty',
				'items[].sku',
			] )
		);
	} );

	it( 'deduplicates fields across multiple records', async () => {
		restClient.post.mockResolvedValue( [
			{ a: 1, b: 2 },
			{ a: 3, c: 4 },
		] );
		const { result } = renderHook( () =>
			useSourceFields( { type: 'api', url: 'https://x' }, [], 'AND' )
		);
		await waitFor( () =>
			expect( result.current.fields ).toEqual( [ 'a', 'b', 'c' ] )
		);
	} );

	it( 'returns the sample records alongside the fields', async () => {
		restClient.post.mockResolvedValue( [ { sku: 'a' }, { sku: 'b' } ] );
		const { result } = renderHook( () =>
			useSourceFields( { type: 'api', url: 'https://x' }, [], 'AND' )
		);
		await waitFor( () =>
			expect( result.current.records ).toEqual( [
				{ sku: 'a' },
				{ sku: 'b' },
			] )
		);
	} );

	it( 'exposes error and empty fields on failure', async () => {
		restClient.post.mockRejectedValue( {
			code: 'bad',
			message: 'boom',
			status: 500,
		} );
		const { result } = renderHook( () =>
			useSourceFields( { type: 'api', url: 'https://x' }, [], 'AND' )
		);
		await waitFor( () => expect( result.current.error ).not.toBeNull() );
		expect( result.current.fields ).toEqual( [] );
	} );
} );
