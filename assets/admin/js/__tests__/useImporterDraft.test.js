jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
	},
} ) );

import { act, renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useImporterDraft } from '../create-import/hooks/useImporterDraft.js';

const ROW = {
	id: 'imp-1',
	name: 'Products',
	description: 'from the feed',
	status: 'published',
	source_type: 'api',
	source_config: { url: 'https://api.test/x' },
	entity_type: 'post',
	post_type: 'post',
	settings: { taxonomy: '' },
	field_mapping: {
		title_source: 'name',
		unique_fields: [ 'sku' ],
		filters: [ { field: 'category', operator: 'is', value: 'Lighting' } ],
		filter_logic: 'OR',
		sku: { field: 'meta:sku' },
	},
};

describe( 'useImporterDraft', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'merges source_type back into sourceConfig', async () => {
		restClient.get.mockResolvedValue( ROW );
		const { result } = renderHook( () => useImporterDraft( 'imp-1' ) );

		await waitFor( () => expect( result.current.phase ).toBe( 'ready' ) );
		expect( result.current.seed.sourceConfig ).toEqual( {
			type: 'api',
			url: 'https://api.test/x',
		} );
	} );

	it( 'lifts filters out of the field mapping', async () => {
		restClient.get.mockResolvedValue( ROW );
		const { result } = renderHook( () => useImporterDraft( 'imp-1' ) );

		await waitFor( () => expect( result.current.phase ).toBe( 'ready' ) );
		expect( result.current.seed.filters ).toEqual(
			ROW.field_mapping.filters
		);
		expect( result.current.seed.filterLogic ).toBe( 'OR' );
		expect( result.current.seed.mapping.filters ).toBeUndefined();
		expect( result.current.seed.mapping.filter_logic ).toBeUndefined();
		expect( result.current.seed.mapping.sku ).toEqual( {
			field: 'meta:sku',
		} );
		expect( result.current.seed.mapping.title_source ).toBe( 'name' );
	} );

	it( 'carries the rest of the row into the seed', async () => {
		restClient.get.mockResolvedValue( ROW );
		const { result } = renderHook( () => useImporterDraft( 'imp-1' ) );

		await waitFor( () => expect( result.current.phase ).toBe( 'ready' ) );
		expect( restClient.get ).toHaveBeenCalledWith( 'importers/imp-1' );
		expect( result.current.seed.name ).toBe( 'Products' );
		expect( result.current.seed.description ).toBe( 'from the feed' );
		expect( result.current.seed.status ).toBe( 'published' );
		expect( result.current.seed.destinationType ).toBe( 'post' );
		expect( result.current.seed.postType ).toBe( 'post' );
		expect( result.current.seed.taxonomy ).toBe( '' );
		expect( result.current.error ).toBeNull();
	} );

	it( 'lifts settings.taxonomy out for term destinations', async () => {
		restClient.get.mockResolvedValue( {
			...ROW,
			entity_type: 'term',
			post_type: '',
			settings: { taxonomy: 'category' },
		} );
		const { result } = renderHook( () => useImporterDraft( 'imp-1' ) );

		await waitFor( () => expect( result.current.phase ).toBe( 'ready' ) );
		expect( result.current.seed.destinationType ).toBe( 'term' );
		expect( result.current.seed.taxonomy ).toBe( 'category' );
	} );

	it( 'reports not_found for a 404', async () => {
		restClient.get.mockRejectedValue( { code: 'not_found', status: 404 } );
		const { result } = renderHook( () => useImporterDraft( 'gone' ) );

		await waitFor( () =>
			expect( result.current.phase ).toBe( 'not_found' )
		);
	} );

	it( 'reports error for anything else', async () => {
		restClient.get.mockRejectedValue( {
			code: 'server_error',
			status: 500,
		} );
		const { result } = renderHook( () => useImporterDraft( 'imp-1' ) );

		await waitFor( () => expect( result.current.phase ).toBe( 'error' ) );
		expect( result.current.error ).toEqual( {
			code: 'server_error',
			status: 500,
		} );
	} );

	it( 'does not fetch without an id', () => {
		const { result } = renderHook( () => useImporterDraft( '' ) );

		expect( restClient.get ).not.toHaveBeenCalled();
		expect( result.current.phase ).toBe( 'not_found' );
	} );

	it( 'reload refetches the row', async () => {
		restClient.get.mockRejectedValueOnce( {
			code: 'server_error',
			status: 500,
		} );
		restClient.get.mockResolvedValueOnce( ROW );
		const { result } = renderHook( () => useImporterDraft( 'imp-1' ) );

		await waitFor( () => expect( result.current.phase ).toBe( 'error' ) );
		act( () => result.current.reload() );

		await waitFor( () => expect( result.current.phase ).toBe( 'ready' ) );
		expect( restClient.get ).toHaveBeenCalledTimes( 2 );
		expect( result.current.error ).toBeNull();
	} );

	it( 'fetches once even if the caller unmounts immediately', async () => {
		restClient.get.mockResolvedValue( ROW );
		const { unmount } = renderHook( () => useImporterDraft( 'imp-1' ) );
		unmount();

		await waitFor( () =>
			expect( restClient.get ).toHaveBeenCalledTimes( 1 )
		);
	} );
} );
