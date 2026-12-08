import { buildPatch } from '../settings/buildPatch.js';

const VALUES = {
	general: { chunk_size: 50 },
	reconciliation: { enabled: true },
	queue: { redis_host: '', redis_port: 6379 },
};

describe( 'buildPatch', () => {
	it( 'is empty when the draft equals the values', () => {
		expect( buildPatch( VALUES, { ...VALUES } ) ).toEqual( {} );
	} );

	it( 'sends only the keys that changed', () => {
		const draft = { ...VALUES, general: { chunk_size: '2' } };

		expect( buildPatch( VALUES, draft ) ).toEqual( {
			general: { chunk_size: '2' },
		} );
	} );

	it( 'sends a changed boolean', () => {
		const draft = { ...VALUES, reconciliation: { enabled: false } };

		expect( buildPatch( VALUES, draft ) ).toEqual( {
			reconciliation: { enabled: false },
		} );
	} );

	it( 'never sends a locked key', () => {
		const draft = {
			...VALUES,
			queue: { redis_host: 'other', redis_port: 6380 },
		};

		expect( buildPatch( VALUES, draft, [ 'queue.redis_host' ] ) ).toEqual( {
			queue: { redis_port: 6380 },
		} );
	} );

	it( 'sends a secret the draft holds, including an empty string to clear it', () => {
		const set = {
			...VALUES,
			queue: { ...VALUES.queue, redis_password: 'pw' },
		};
		const clear = {
			...VALUES,
			queue: { ...VALUES.queue, redis_password: '' },
		};

		expect( buildPatch( VALUES, set ) ).toEqual( {
			queue: { redis_password: 'pw' },
		} );
		expect( buildPatch( VALUES, clear ) ).toEqual( {
			queue: { redis_password: '' },
		} );
	} );

	it( 'skips a secret the draft never touched', () => {
		const draft = {
			...VALUES,
			queue: { ...VALUES.queue, redis_password: undefined },
		};

		expect( buildPatch( VALUES, draft ) ).toEqual( {} );
	} );

	it( 'tolerates missing arguments', () => {
		expect( buildPatch( undefined, undefined ) ).toEqual( {} );
		expect( buildPatch( VALUES, null ) ).toEqual( {} );
		expect( buildPatch( null, VALUES ) ).toEqual( VALUES );
	} );

	it( 'tolerates locked passed as null', () => {
		const draft = { ...VALUES, general: { chunk_size: '2' } };

		expect( buildPatch( VALUES, draft, null ) ).toEqual( {
			general: { chunk_size: '2' },
		} );
	} );

	it( 'omits a section when all its changed keys are locked', () => {
		const draft = {
			...VALUES,
			queue: { ...VALUES.queue, redis_host: 'other' },
		};

		expect( buildPatch( VALUES, draft, [ 'queue.redis_host' ] ) ).toEqual(
			{}
		);
	} );

	it( 'compares a list by its items', () => {
		const values = { general: { last_import_columns: [ 'post' ] } };
		expect(
			buildPatch( values, {
				general: { last_import_columns: [ 'post' ] },
			} )
		).toEqual( {} );
		expect(
			buildPatch( values, {
				general: { last_import_columns: [ 'post', 'page' ] },
			} )
		).toEqual( { general: { last_import_columns: [ 'post', 'page' ] } } );
	} );
} );
