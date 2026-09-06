jest.mock( '@wordpress/api-fetch', () => {
	const fn = jest.fn();
	fn.use = jest.fn();
	fn.createNonceMiddleware = jest.fn( () => 'nonce-mw' );
	fn.createRootURLMiddleware = jest.fn( () => 'root-mw' );
	return { __esModule: true, default: fn };
} );

import apiFetch from '@wordpress/api-fetch';
import { restClient, __resetForTests } from '../shared/restClient.js';

describe( 'restClient', () => {
	beforeEach( () => {
		apiFetch.mockReset();
		apiFetch.use.mockReset();
		global.window.fluxImporterMain = {
			restUrl: 'https://example.test/wp-json/wp/v2/fluximporter/',
			restNonce: 'abc123',
			isDev: false,
		};
		__resetForTests();
	} );

	it( 'installs nonce + root URL middleware on first use', async () => {
		apiFetch.mockResolvedValue( [] );
		await restClient.get( 'importers' );
		expect( apiFetch.createNonceMiddleware ).toHaveBeenCalledWith(
			'abc123'
		);
		expect( apiFetch.use ).toHaveBeenCalledWith( 'nonce-mw' );
		expect( apiFetch.use ).toHaveBeenCalledWith( 'root-mw' );
	} );

	it( 'prepends the plugin REST path to requests', async () => {
		apiFetch.mockResolvedValue( { ok: true } );
		await restClient.get( 'importers' );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp/v2/fluximporter/importers',
			method: 'GET',
		} );
	} );

	it( 'normalizes errors to { code, message, status }', async () => {
		apiFetch.mockRejectedValue( {
			code: 'rest_not_found',
			message: 'Not found',
			data: { status: 404 },
		} );
		await expect(
			restClient.delete( 'importers/missing' )
		).rejects.toEqual( {
			code: 'rest_not_found',
			message: 'Not found',
			status: 404,
			data: { status: 404 },
		} );
	} );

	it( 'falls back to generic error shape on opaque failures', async () => {
		apiFetch.mockRejectedValue( new TypeError( 'network down' ) );
		await expect( restClient.get( 'importers' ) ).rejects.toEqual( {
			code: 'network_error',
			message: 'network down',
			status: 0,
			data: null,
		} );
	} );

	it( 'unwraps {success: true, data: X} envelopes', async () => {
		apiFetch.mockResolvedValue( { success: true, data: [ { id: 'a' } ] } );
		await expect( restClient.get( 'importers' ) ).resolves.toEqual( [
			{ id: 'a' },
		] );
	} );

	it( 'returns raw response when not envelope-shaped', async () => {
		apiFetch.mockResolvedValue( [ { id: 'a' } ] );
		await expect( restClient.get( 'importers' ) ).resolves.toEqual( [
			{ id: 'a' },
		] );
	} );

	it( 'returns response unchanged when success is not strictly true', async () => {
		apiFetch.mockResolvedValue( {
			success: 'partial',
			data: { partial: true },
			warnings: [ 'x' ],
		} );
		await expect( restClient.get( 'importers' ) ).resolves.toEqual( {
			success: 'partial',
			data: { partial: true },
			warnings: [ 'x' ],
		} );
	} );

	it( 'patch sends the body with the PATCH verb', async () => {
		apiFetch.mockResolvedValue( { id: 'imp-1' } );

		await restClient.patch( 'importers/imp-1', { name: 'Products' } );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp/v2/fluximporter/importers/imp-1',
			method: 'PATCH',
			data: { name: 'Products' },
		} );
	} );

	it( 'patch normalizes errors like other helpers', async () => {
		apiFetch.mockRejectedValue( {
			code: 'validation_failed',
			message: 'Importer is not valid',
			data: { status: 422, errors: { unique_field: 'required' } },
		} );

		await expect(
			restClient.patch( 'importers/imp-1', { name: '' } )
		).rejects.toEqual( {
			code: 'validation_failed',
			message: 'Importer is not valid',
			status: 422,
			data: { status: 422, errors: { unique_field: 'required' } },
		} );
	} );

	it( 'postMultipart sends FormData without setting Content-Type', async () => {
		apiFetch.mockResolvedValue( { success: true, data: { id: 42 } } );
		const fd = new FormData();
		fd.append( 'file', new Blob( [ 'x' ] ), 'sample.json' );

		await restClient.postMultipart( 'files', fd );

		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/wp/v2/fluximporter/files',
			method: 'POST',
			body: fd,
		} );
	} );

	it( 'postMultipart unwraps the envelope like other helpers', async () => {
		apiFetch.mockResolvedValue( {
			success: true,
			data: { id: 7, name: 'a.json' },
		} );
		const fd = new FormData();
		await expect(
			restClient.postMultipart( 'files', fd )
		).resolves.toEqual( {
			id: 7,
			name: 'a.json',
		} );
	} );

	it( 'postMultipart normalizes errors like other helpers', async () => {
		apiFetch.mockRejectedValue( {
			code: 'invalid_type',
			message: 'bad',
			data: { status: 400 },
		} );
		const fd = new FormData();
		await expect( restClient.postMultipart( 'files', fd ) ).rejects.toEqual(
			{
				code: 'invalid_type',
				message: 'bad',
				status: 400,
				data: { status: 400 },
			}
		);
	} );

	it( 'carries error data through so validation lists survive', async () => {
		apiFetch.mockRejectedValue( {
			code: 'validation_failed',
			message: 'Importer is not valid',
			data: {
				status: 422,
				errors: [ 'mapping_required', 'unique_field_required' ],
			},
		} );

		await expect(
			restClient.post( 'importers/x/publish' )
		).rejects.toEqual( {
			code: 'validation_failed',
			message: 'Importer is not valid',
			status: 422,
			data: {
				status: 422,
				errors: [ 'mapping_required', 'unique_field_required' ],
			},
		} );
	} );

	it( 'normalizes data to null when the error carries none', async () => {
		apiFetch.mockRejectedValue( {
			code: 'importer_not_found',
			message: 'Importer not found',
		} );

		await expect( restClient.get( 'importers/x' ) ).rejects.toEqual( {
			code: 'importer_not_found',
			message: 'Importer not found',
			status: 0,
			data: null,
		} );
	} );

	it( 'still normalizes a thrown non-REST error', async () => {
		apiFetch.mockRejectedValue( new Error( 'offline' ) );

		await expect( restClient.get( 'importers' ) ).rejects.toEqual( {
			code: 'network_error',
			message: 'offline',
			status: 0,
			data: null,
		} );
	} );
} );
