jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
		patch: jest.fn(),
	},
} ) );

import { renderHook, act } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useCreateImport } from '../create-import/hooks/useCreateImport.js';

describe( 'useCreateImport', () => {
	beforeEach( () => {
		restClient.post.mockReset();
		restClient.patch.mockReset();
	} );

	it( 'initializes with empty state on step 0', () => {
		const { result } = renderHook( () => useCreateImport() );
		expect( result.current.name ).toBe( '' );
		expect( result.current.description ).toBe( '' );
		expect( result.current.currentStep ).toBe( 0 );
		expect( result.current.status ).toBe( 'draft' );
		expect( result.current.isSaving ).toBe( false );
		expect( result.current.error ).toBeNull();
	} );

	it( 'setName updates state', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () => result.current.setName( 'Products' ) );
		expect( result.current.name ).toBe( 'Products' );
	} );

	it( 'setDescription updates state', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () => result.current.setDescription( 'Legacy API products' ) );
		expect( result.current.description ).toBe( 'Legacy API products' );
	} );

	it( 'goToStep clamps to the 0..4 range', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () => result.current.goToStep( 3 ) );
		expect( result.current.currentStep ).toBe( 3 );
		act( () => result.current.goToStep( 99 ) );
		expect( result.current.currentStep ).toBe( 4 );
		act( () => result.current.goToStep( -1 ) );
		expect( result.current.currentStep ).toBe( 0 );
	} );

	it( 'saveAsDraft POSTs to importers and resolves with the new id', async () => {
		restClient.post.mockResolvedValue( {
			id: 'imp-new',
			name: 'Products',
			status: 'draft',
		} );
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setName( 'Products' ) );
		act( () => result.current.setDescription( 'Legacy API products' ) );

		let savedId;
		await act( async () => {
			savedId = await result.current.saveAsDraft();
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
			name: 'Products',
			description: 'Legacy API products',
			status: 'draft',
			source_type: '',
			source_config: { type: '' },
			entity_type: 'post',
			post_type: '',
			unique_field: '',
			field_mapping: {
				filters: [],
				filter_logic: 'AND',
			},
			settings: {},
		} );
		expect( savedId ).toBe( 'imp-new' );
		expect( result.current.error ).toBeNull();
	} );

	it( 'saveAsDraft surfaces errors and clears isSaving', async () => {
		restClient.post.mockRejectedValue( {
			code: 'rest_invalid',
			message: 'Name required',
			status: 400,
		} );
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setName( '' ) );

		await act( async () => {
			try {
				await result.current.saveAsDraft();
			} catch ( e ) {
				// expected
			}
		} );

		expect( result.current.error ).toEqual( {
			code: 'rest_invalid',
			message: 'Name required',
			status: 400,
		} );
		expect( result.current.isSaving ).toBe( false );
	} );

	it( 'initializes new step state with empty values', () => {
		const { result } = renderHook( () => useCreateImport() );
		expect( result.current.sourceConfig ).toEqual( { type: '' } );
		expect( result.current.destinationType ).toBe( '' );
		expect( result.current.postType ).toBe( '' );
		expect( result.current.taxonomy ).toBe( '' );
	} );

	it( 'setSourceType updates sourceConfig.type', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () => result.current.setSourceType( 'api' ) );
		expect( result.current.sourceConfig ).toEqual( { type: 'api' } );
	} );

	it( 'setDestinationType updates destinationType', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () => result.current.setDestinationType( 'user' ) );
		expect( result.current.destinationType ).toBe( 'user' );
	} );

	it( 'setPostType updates postType', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () => result.current.setPostType( 'page' ) );
		expect( result.current.postType ).toBe( 'page' );
	} );

	it( 'setTaxonomy updates taxonomy', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () => result.current.setTaxonomy( 'category' ) );
		expect( result.current.taxonomy ).toBe( 'category' );
	} );

	it( 'saveAsDraft sends source_type + entity_type + post_type for post destinations', async () => {
		restClient.post.mockResolvedValue( { id: 'imp-new' } );
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setName( 'Products' ) );
		act( () => result.current.setSourceType( 'api' ) );
		act( () => result.current.setDestinationType( 'post' ) );
		act( () => result.current.setPostType( 'page' ) );

		await act( async () => {
			await result.current.saveAsDraft();
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
			name: 'Products',
			description: '',
			status: 'draft',
			source_type: 'api',
			source_config: { type: 'api' },
			entity_type: 'post',
			post_type: 'page',
			unique_field: '',
			field_mapping: {
				filters: [],
				filter_logic: 'AND',
			},
			settings: {},
		} );
	} );

	it( 'saveAsDraft sends settings.taxonomy for term destinations', async () => {
		restClient.post.mockResolvedValue( { id: 'imp-new' } );
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setName( 'Genres' ) );
		act( () => result.current.setSourceType( 'api' ) );
		act( () => result.current.setDestinationType( 'term' ) );
		act( () => result.current.setTaxonomy( 'category' ) );

		await act( async () => {
			await result.current.saveAsDraft();
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
			name: 'Genres',
			description: '',
			status: 'draft',
			source_type: 'api',
			source_config: { type: 'api' },
			entity_type: 'term',
			post_type: '',
			unique_field: '',
			field_mapping: {
				filters: [],
				filter_logic: 'AND',
			},
			settings: { taxonomy: 'category' },
		} );
	} );

	it( 'saveAsDraft defaults entity_type to "post" when destinationType is empty', async () => {
		restClient.post.mockResolvedValue( { id: 'imp-new' } );
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setName( 'X' ) );

		await act( async () => {
			await result.current.saveAsDraft();
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
			name: 'X',
			description: '',
			status: 'draft',
			source_type: '',
			source_config: { type: '' },
			entity_type: 'post',
			post_type: '',
			unique_field: '',
			field_mapping: {
				filters: [],
				filter_logic: 'AND',
			},
			settings: {},
		} );
	} );

	it( 'updateSourceConfig merges partials into sourceConfig', () => {
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setSourceType( 'api' ) );
		act( () =>
			result.current.updateSourceConfig( {
				url: 'https://example.com',
				method: 'GET',
			} )
		);

		expect( result.current.sourceConfig ).toEqual( {
			type: 'api',
			url: 'https://example.com',
			method: 'GET',
		} );

		act( () =>
			result.current.updateSourceConfig( { method: 'POST', body: '{}' } )
		);

		expect( result.current.sourceConfig ).toEqual( {
			type: 'api',
			url: 'https://example.com',
			method: 'POST',
			body: '{}',
		} );
	} );

	it( 'setSourceType resets sibling sourceConfig fields', () => {
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setSourceType( 'api' ) );
		act( () =>
			result.current.updateSourceConfig( {
				url: 'https://x',
				body: '{}',
			} )
		);

		expect( result.current.sourceConfig ).toEqual( {
			type: 'api',
			url: 'https://x',
			body: '{}',
		} );

		act( () => result.current.setSourceType( 'file' ) );

		expect( result.current.sourceConfig ).toEqual( { type: 'file' } );
	} );

	it( 'saveAsDraft includes source_config in the payload', async () => {
		restClient.post.mockResolvedValue( { id: 'imp-new' } );
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setName( 'P' ) );
		act( () => result.current.setSourceType( 'api' ) );
		act( () =>
			result.current.updateSourceConfig( {
				url: 'https://x',
				method: 'GET',
				headers: { Authorization: 'Bearer abc' },
				body: '',
			} )
		);
		act( () => result.current.setDestinationType( 'post' ) );

		await act( async () => {
			await result.current.saveAsDraft();
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
			name: 'P',
			description: '',
			status: 'draft',
			source_type: 'api',
			source_config: {
				type: 'api',
				url: 'https://x',
				method: 'GET',
				headers: { Authorization: 'Bearer abc' },
				body: '',
			},
			entity_type: 'post',
			post_type: '',
			unique_field: '',
			field_mapping: {
				filters: [],
				filter_logic: 'AND',
			},
			settings: {},
		} );
	} );

	it( 'initializes filters as empty array and filterLogic as AND', () => {
		const { result } = renderHook( () => useCreateImport() );
		expect( result.current.filters ).toEqual( [] );
		expect( result.current.filterLogic ).toBe( 'AND' );
	} );

	it( 'updateFilters replaces the filters array', () => {
		const { result } = renderHook( () => useCreateImport() );
		const next = [
			{ field: 'status', operator: 'equals', value: 'published' },
		];
		act( () => result.current.updateFilters( next ) );
		expect( result.current.filters ).toEqual( next );
	} );

	it( 'setFilterLogic updates the logic', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () => result.current.setFilterLogic( 'OR' ) );
		expect( result.current.filterLogic ).toBe( 'OR' );
	} );

	it( 'initializes mapping as empty object', () => {
		const { result } = renderHook( () => useCreateImport() );
		expect( result.current.mapping ).toEqual( {} );
	} );

	it( 'updateMapping replaces the mapping object', () => {
		const { result } = renderHook( () => useCreateImport() );
		act( () =>
			result.current.updateMapping( {
				title_source: 'name',
				name: 'post_title',
			} )
		);
		expect( result.current.mapping ).toEqual( {
			title_source: 'name',
			name: 'post_title',
		} );
	} );

	it( 'saveAsDraft sends field_mapping with filters + filter_logic nested and entity_type top-level', async () => {
		restClient.post.mockResolvedValue( { id: 'imp-k' } );
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setName( 'K' ) );
		act( () => result.current.setSourceType( 'api' ) );
		act( () => result.current.setDestinationType( 'post' ) );
		act( () => result.current.setPostType( 'post' ) );
		act( () =>
			result.current.updateFilters( [
				{ field: 'status', operator: 'equals', value: 'published' },
			] )
		);
		act( () => result.current.setFilterLogic( 'OR' ) );
		act( () =>
			result.current.updateMapping( {
				title_source: 'name',
				name: 'post_title',
			} )
		);

		await act( async () => {
			await result.current.saveAsDraft();
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'importers', {
			name: 'K',
			description: '',
			status: 'draft',
			source_type: 'api',
			source_config: { type: 'api' },
			entity_type: 'post',
			post_type: 'post',
			unique_field: '',
			field_mapping: {
				title_source: 'name',
				name: 'post_title',
				filters: [
					{ field: 'status', operator: 'equals', value: 'published' },
				],
				filter_logic: 'OR',
			},
			settings: {},
		} );
	} );

	it( 'starts from a seed when one is given', () => {
		const { result } = renderHook( () =>
			useCreateImport( {
				name: 'Products',
				status: 'published',
				sourceConfig: { type: 'api', url: 'https://api.test/x' },
				filters: [ { field: 'a', operator: 'is', value: 'b' } ],
				filterLogic: 'OR',
				mapping: { sku: { field: 'meta:sku' } },
				destinationType: 'post',
				postType: 'post',
				taxonomy: '',
				description: '',
			} )
		);

		expect( result.current.name ).toBe( 'Products' );
		expect( result.current.status ).toBe( 'published' );
		expect( result.current.sourceConfig.type ).toBe( 'api' );
		expect( result.current.filterLogic ).toBe( 'OR' );
		expect( result.current.filters ).toEqual( [
			{ field: 'a', operator: 'is', value: 'b' },
		] );
		expect( result.current.mapping ).toEqual( {
			sku: { field: 'meta:sku' },
		} );
		expect( result.current.destinationType ).toBe( 'post' );
		expect( result.current.postType ).toBe( 'post' );
		expect( result.current.currentStep ).toBe( 0 );
	} );

	it( 'saveChanges PATCHes the importer and leaves status alone', async () => {
		restClient.patch.mockResolvedValue( { id: 'imp-1' } );
		const { result } = renderHook( () =>
			useCreateImport(
				{ name: 'Products', status: 'published' },
				'imp-1'
			)
		);

		await act( async () => {
			await result.current.saveChanges();
		} );

		expect( restClient.patch ).toHaveBeenCalledTimes( 1 );
		const [ path, payload ] = restClient.patch.mock.calls[ 0 ];
		expect( path ).toBe( 'importers/imp-1' );
		expect( payload ).not.toHaveProperty( 'status' );
		expect( payload.name ).toBe( 'Products' );
		expect( restClient.post ).not.toHaveBeenCalled();
		expect( result.current.isSaving ).toBe( false );
	} );

	it( 'surfaces a 422 from saveChanges as validation errors', async () => {
		restClient.patch.mockRejectedValue( {
			code: 'validation_failed',
			status: 422,
			data: { errors: { unique_field: 'required' } },
		} );
		const { result } = renderHook( () =>
			useCreateImport( { name: 'Products' }, 'imp-1' )
		);

		await act( async () => {
			await expect( result.current.saveChanges() ).rejects.toBeDefined();
		} );

		expect( result.current.validationErrors ).toEqual( [
			'unique_field: required',
		] );
		expect( result.current.isSaving ).toBe( false );
	} );

	it( 'saveChanges does nothing without an importer id', async () => {
		const { result } = renderHook( () => useCreateImport() );

		let saved;
		await act( async () => {
			saved = await result.current.saveChanges();
		} );

		expect( saved ).toBeNull();
		expect( restClient.patch ).not.toHaveBeenCalled();
	} );

	it( 'saveAsDraft still POSTs when no seed or id is given', async () => {
		restClient.post.mockResolvedValue( { id: 'imp-new' } );
		const { result } = renderHook( () => useCreateImport() );

		act( () => result.current.setName( 'Products' ) );

		await act( async () => {
			await result.current.saveAsDraft();
		} );

		expect( restClient.patch ).not.toHaveBeenCalled();
		expect( restClient.post ).toHaveBeenCalledWith(
			'importers',
			expect.objectContaining( { status: 'draft', unique_field: '' } )
		);
		expect( result.current.validationErrors ).toEqual( [] );
	} );

	it( 'saveAsDraft surfaces a 422 as validation errors too', async () => {
		restClient.post.mockRejectedValue( {
			code: 'validation_failed',
			status: 422,
			data: { errors: { name: 'required' } },
		} );
		const { result } = renderHook( () => useCreateImport() );

		await act( async () => {
			await expect( result.current.saveAsDraft() ).rejects.toBeDefined();
		} );

		expect( result.current.validationErrors ).toEqual( [
			'name: required',
		] );
	} );
} );
