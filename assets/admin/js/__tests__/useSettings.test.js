jest.mock( '../shared/restClient.js', () => ( {
	__esModule: true,
	restClient: {
		get: jest.fn(),
		patch: jest.fn(),
		post: jest.fn(),
	},
} ) );

import { act, renderHook, waitFor } from '@testing-library/react';
import { restClient } from '../shared/restClient.js';
import {
	SETTINGS_PHASES,
	normalizeEnvelope,
	useSettings,
} from '../settings/hooks/useSettings.js';

const ENVELOPE = {
	values: {
		general: { chunk_size: 50 },
		queue: { redis_host: '', redis_port: 6379 },
	},
	locked: [],
	secrets: { 'queue.redis_password': false },
};

describe( 'normalizeEnvelope', () => {
	it( 'fills every part in', () => {
		expect( normalizeEnvelope( undefined ) ).toEqual( {
			values: {},
			locked: [],
			secrets: {},
			agent: null,
		} );
		expect(
			normalizeEnvelope( { values: { a: {} }, locked: 'x' } )
		).toEqual( {
			values: { a: {} },
			locked: [],
			secrets: {},
			agent: null,
		} );
	} );
} );

describe( 'useSettings', () => {
	beforeEach( () => jest.clearAllMocks() );

	it( 'loads the envelope and becomes ready', async () => {
		restClient.get.mockResolvedValue( ENVELOPE );
		const { result } = renderHook( () => useSettings() );

		expect( result.current.phase ).toBe( SETTINGS_PHASES.LOADING );
		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.READY )
		);
		expect( restClient.get ).toHaveBeenCalledWith( 'settings' );
		expect( result.current.values ).toEqual( ENVELOPE.values );
		expect( result.current.locked ).toEqual( [] );
		expect( result.current.secrets ).toEqual( ENVELOPE.secrets );
		expect( result.current.error ).toBeNull();
	} );

	it( 'reports a failed load and can reload', async () => {
		restClient.get.mockRejectedValueOnce( {
			code: 'network_error',
			message: 'boom',
			status: 0,
		} );
		restClient.get.mockResolvedValueOnce( ENVELOPE );
		const { result } = renderHook( () => useSettings() );

		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.ERROR )
		);
		expect( result.current.error.message ).toBe( 'boom' );

		act( () => result.current.reload() );
		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.READY )
		);
		expect( restClient.get ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'save patches and adopts the response', async () => {
		restClient.get.mockResolvedValue( ENVELOPE );
		const next = {
			...ENVELOPE,
			values: { ...ENVELOPE.values, general: { chunk_size: 2 } },
		};
		restClient.patch.mockResolvedValue( next );
		const { result } = renderHook( () => useSettings() );
		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.READY )
		);

		let returned;
		await act( async () => {
			returned = await result.current.save( {
				general: { chunk_size: '2' },
			} );
		} );

		expect( restClient.patch ).toHaveBeenCalledWith( 'settings', {
			general: { chunk_size: '2' },
		} );
		expect( returned.values.general.chunk_size ).toBe( 2 );
		expect( result.current.values.general.chunk_size ).toBe( 2 );
	} );

	it( 'save rejects with the server error untouched', async () => {
		restClient.get.mockResolvedValue( ENVELOPE );
		const failure = {
			code: 'validation_failed',
			message: 'Settings are not valid',
			status: 422,
			data: { errors: { 'general.chunk_size': 'range' } },
		};
		restClient.patch.mockRejectedValue( failure );
		const { result } = renderHook( () => useSettings() );
		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.READY )
		);

		await expect( result.current.save( { general: {} } ) ).rejects.toBe(
			failure
		);
		expect( result.current.values ).toEqual( ENVELOPE.values );
	} );

	it( 'reset posts and adopts the defaults', async () => {
		restClient.get.mockResolvedValue( {
			...ENVELOPE,
			values: { ...ENVELOPE.values, general: { chunk_size: 2 } },
		} );
		restClient.post.mockResolvedValue( ENVELOPE );
		const { result } = renderHook( () => useSettings() );
		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.READY )
		);

		await act( async () => {
			await result.current.reset();
		} );

		expect( restClient.post ).toHaveBeenCalledWith( 'settings/reset' );
		expect( result.current.values.general.chunk_size ).toBe( 50 );
	} );

	it( 'a save in flight still resolves once the caller is gone', async () => {
		restClient.get.mockResolvedValue( ENVELOPE );
		let resolvePatch;
		restClient.patch.mockReturnValue(
			new Promise( ( resolve ) => {
				resolvePatch = resolve;
			} )
		);
		const { result, unmount } = renderHook( () => useSettings() );
		await waitFor( () =>
			expect( result.current.phase ).toBe( SETTINGS_PHASES.READY )
		);

		const pending = result.current.save( { general: { chunk_size: '2' } } );
		unmount();
		await act( async () => {
			resolvePatch( ENVELOPE );
		} );

		// adopt() skips the setState it can no longer deliver, but the promise the
		// caller holds is the hook's own chain and still answers the envelope.
		await expect( pending ).resolves.toEqual( {
			values: ENVELOPE.values,
			locked: [],
			secrets: ENVELOPE.secrets,
			agent: null,
		} );
	} );
} );
