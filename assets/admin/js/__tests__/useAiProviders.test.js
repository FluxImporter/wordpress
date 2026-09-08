jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: { get: jest.fn() },
} ) );

import { renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useAiProviders } from '../shared/useAiProviders.js';

describe( 'useAiProviders', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'loads providers and the configured state', async () => {
		restClient.get.mockResolvedValue( {
			providers: [
				{
					id: 'openai',
					label: 'OpenAI',
					default_model: 'gpt-4o-mini',
					models: [ 'gpt-4o-mini' ],
				},
			],
			configured: true,
			provider: 'openai',
		} );
		const { result } = renderHook( () => useAiProviders() );

		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( restClient.get ).toHaveBeenCalledWith( 'ai/providers' );
		expect( result.current.providers[ 0 ].id ).toBe( 'openai' );
		expect( result.current.configured ).toBe( true );
		expect( result.current.provider ).toBe( 'openai' );
	} );

	it( 'reports a failure and leaves an empty list', async () => {
		restClient.get.mockRejectedValue( { message: 'boom' } );
		const { result } = renderHook( () => useAiProviders() );

		await waitFor( () => expect( result.current.isLoading ).toBe( false ) );
		expect( result.current.error.message ).toBe( 'boom' );
		expect( result.current.providers ).toEqual( [] );
		expect( result.current.configured ).toBe( false );
	} );
} );
