jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		post: jest.fn(),
	},
} ) );

import { renderHook, act } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useCreateImport } from '../create-import/hooks/useCreateImport.js';

describe( 'useCreateImport', () => {
	beforeEach( () => {
		restClient.post.mockReset();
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
			entity_type: 'post',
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
} );
