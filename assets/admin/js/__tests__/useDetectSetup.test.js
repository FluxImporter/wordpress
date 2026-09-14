jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: { post: jest.fn() },
} ) );

import { act, renderHook } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useDetectSetup } from '../shared/useDetectSetup.js';

const PAYLOAD = {
	type: 'file',
	config: { path: '/tmp/sample.json' },
};

describe( 'useDetectSetup', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'posts the payload and resolves with the result', async () => {
		const answer = {
			entity_type: 'post',
			post_type: 'product',
			taxonomy: '',
			record_path: 'products',
			unique_fields: [ 'sku' ],
			confidence: 0.82,
			reasoning: 'Each record has a sku and a price.',
			dropped: [],
		};
		restClient.post.mockResolvedValue( answer );
		const { result } = renderHook( () => useDetectSetup() );

		let returned;
		await act( async () => {
			returned = await result.current.detect( PAYLOAD );
		} );

		expect( restClient.post ).toHaveBeenCalledWith(
			'ai/detect-setup',
			PAYLOAD
		);
		expect( returned ).toEqual( answer );
		expect( result.current.result ).toEqual( answer );
		expect( result.current.isLoading ).toBe( false );
	} );

	it( 'keeps a failure as error and resolves with null', async () => {
		restClient.post.mockRejectedValue( {
			code: 'ai_not_configured',
			message: 'Connect an AI provider',
			status: 409,
		} );
		const { result } = renderHook( () => useDetectSetup() );

		let returned;
		await act( async () => {
			returned = await result.current.detect( PAYLOAD );
		} );

		expect( returned ).toBeNull();
		expect( result.current.error.status ).toBe( 409 );
		expect( result.current.result ).toBeNull();
	} );

	it( 'clears the result and error on reset', async () => {
		restClient.post.mockRejectedValue( {
			code: 'ai_request_failed',
			message: 'boom',
			status: 502,
		} );
		const { result } = renderHook( () => useDetectSetup() );

		await act( async () => {
			await result.current.detect( PAYLOAD );
		} );
		expect( result.current.error ).not.toBeNull();

		act( () => {
			result.current.reset();
		} );

		expect( result.current.result ).toBeNull();
		expect( result.current.error ).toBeNull();
	} );
} );
