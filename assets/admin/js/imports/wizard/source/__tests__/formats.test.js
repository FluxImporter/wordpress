import { formatOf, formatOfType } from '../formats.js';

describe( 'formatOfType', () => {
	it( 'names the format of each media type the shared contract lists', () => {
		expect( formatOfType( 'application/jsonl' ) ).toBe( 'jsonl' );
		expect( formatOfType( 'application/x-ndjson' ) ).toBe( 'jsonl' );
		expect( formatOfType( 'application/jsonlines' ) ).toBe( 'jsonl' );
		expect( formatOfType( 'application/x-jsonlines' ) ).toBe( 'jsonl' );
		expect( formatOfType( 'application/json' ) ).toBe( 'json' );
		expect( formatOfType( 'application/feed+json' ) ).toBe( 'json' );
		expect( formatOfType( 'text/csv' ) ).toBe( 'csv' );
		expect( formatOfType( 'application/csv' ) ).toBe( 'csv' );
		expect( formatOfType( 'application/xml' ) ).toBe( 'xml' );
		expect( formatOfType( 'text/xml' ) ).toBe( 'xml' );
		expect( formatOfType( 'application/rss+xml' ) ).toBe( 'xml' );
		expect(
			formatOfType(
				'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
			)
		).toBe( 'xlsx' );
	} );

	it( 'names none for other types, or none at all', () => {
		// RFC 7464 records start with RS (0x1E), which the JSON Lines reader doesn't strip.
		expect( formatOfType( 'application/json-seq' ) ).toBeNull();
		expect( formatOfType( 'text/plain' ) ).toBeNull();
		expect( formatOfType( 'application/octet-stream' ) ).toBeNull();
		expect( formatOfType( 'constructor' ) ).toBeNull();
		expect( formatOfType( '' ) ).toBeNull();
		expect( formatOfType( undefined ) ).toBeNull();
	} );
} );

describe( 'formatOf', () => {
	it( 'reads an address’s extension, and none from a Relay address', () => {
		expect( formatOf( 'https://x.example/feed.ndjson?page=2' ) ).toBe(
			'jsonl'
		);
		expect( formatOf( 'https://relay.example/v1/sources/stock' ) ).toBe(
			null
		);
	} );
} );
