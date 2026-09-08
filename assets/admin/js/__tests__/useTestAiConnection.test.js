jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: { post: jest.fn() },
} ) );

import { act, renderHook } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import { useTestAiConnection } from '../shared/useTestAiConnection.js';

describe( 'useTestAiConnection', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'posts the draft values and keeps the result', async () => {
		restClient.post.mockResolvedValue( {
			ok: true,
			models_count: 3,
			model_listed: false,
			model: 'x',
		} );
		const { result } = renderHook( () => useTestAiConnection() );

		await act( async () => {
			await result.current.test( {
				provider: 'openai',
				api_key: 'sk',
				model: 'x',
			} );
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'settings/ai/test', {
			provider: 'openai',
			api_key: 'sk',
			model: 'x',
		} );
		expect( result.current.result.models_count ).toBe( 3 );
		expect( result.current.error ).toBeNull();
		expect( result.current.isTesting ).toBe( false );
	} );

	it( 'keeps the error and can reset', async () => {
		restClient.post.mockRejectedValue( {
			code: 'ai_request_failed',
			message: 'The AI provider answered 401',
			status: 502,
		} );
		const { result } = renderHook( () => useTestAiConnection() );

		await act( async () => {
			await result.current.test( { provider: 'openai' } );
		} );
		expect( result.current.error.message ).toMatch( /401/ );
		expect( result.current.result ).toBeNull();

		act( () => result.current.reset() );
		expect( result.current.error ).toBeNull();
	} );
} );
