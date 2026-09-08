jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: { post: jest.fn() },
} ) );

import { act, renderHook } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useSuggestMappings } from '../shared/useSuggestMappings.js';

const PAYLOAD = {
	sample_records: [ { sku: 'a' } ],
	source_fields: [ 'sku' ],
	entity_type: 'post',
	post_type: 'post',
	taxonomy: '',
};

describe( 'useSuggestMappings', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'posts the payload and resolves with the result', async () => {
		const answer = {
			title_source: 'name',
			mappings: [],
			unique_fields: [],
			confidence: 0.5,
			reasoning: 'r',
			dropped: [],
		};
		restClient.post.mockResolvedValue( answer );
		const { result } = renderHook( () => useSuggestMappings() );

		let returned;
		await act( async () => {
			returned = await result.current.suggest( PAYLOAD );
		} );

		expect( restClient.post ).toHaveBeenCalledWith(
			'ai/suggest-mappings',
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
		const { result } = renderHook( () => useSuggestMappings() );

		let returned;
		await act( async () => {
			returned = await result.current.suggest( PAYLOAD );
		} );

		expect( returned ).toBeNull();
		expect( result.current.error.status ).toBe( 409 );
		expect( result.current.result ).toBeNull();
	} );
} );
