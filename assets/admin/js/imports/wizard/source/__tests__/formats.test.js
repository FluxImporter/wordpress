import { formatOf, formatOfSource, formatOfType } from '../formats.js';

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

describe( 'formatOfSource', () => {
	const kinds = [
		{
			kind: 'airtable',
			label: 'Airtable',
			form: { label: 'Airtable', format: 'jsonl', fields: [] },
		},
		{ kind: 'sftp', label: 'SFTP', form: { label: 'SFTP', fields: [] } },
		{ kind: 'sqlserver', label: 'SQL Server', form: null },
	];

	it( 'proposes a saved source’s format from its provider form before its address', () => {
		expect(
			formatOfSource(
				{ kind: 'airtable', config: { path: 'export.csv' } },
				undefined,
				kinds
			)
		).toEqual( { format: 'jsonl', confirm: false } );
		// A Pro plugin older than form formats still gives JSON Lines for SQL Server.
		expect(
			formatOfSource(
				{ kind: 'sqlserver', config: {} },
				undefined,
				kinds
			)
		).toEqual( { format: 'jsonl', confirm: false } );
		expect(
			formatOfSource( { kind: 'sqlserver', config: {} }, undefined, null )
		).toEqual( { format: 'jsonl', confirm: false } );
	} );

	it( 'proposes JSON Lines for every SQL kind, with or without a form format', () => {
		const sql = [
			{
				kind: 'mysql',
				label: 'MySQL or MariaDB',
				form: {
					label: 'MySQL or MariaDB',
					format: 'jsonl',
					fields: [],
				},
			},
			{
				kind: 'postgres',
				label: 'PostgreSQL',
				form: { label: 'PostgreSQL', fields: [] },
			},
		];
		for ( const kind of [ 'mysql', 'postgres', 'sqlserver' ] ) {
			expect(
				formatOfSource(
					{ kind, config: { query: 'SELECT 1' } },
					undefined,
					sql
				)
			).toEqual( { format: 'jsonl', confirm: false } );
			expect(
				formatOfSource( { kind, config: {} }, undefined, null )
			).toEqual( { format: 'jsonl', confirm: false } );
		}
	} );

	it( 'still proposes a file connector’s format from its path, and a URL source’s from its address or type', () => {
		expect(
			formatOfSource(
				{ kind: 'sftp', config: { path: '/out/stock.xml' } },
				undefined,
				kinds
			)
		).toEqual( { format: 'xml', confirm: true } );
		expect(
			formatOfSource( { kind: 'sftp', config: {} }, undefined, kinds )
		).toEqual( { format: 'csv', confirm: true } );
		expect(
			formatOfSource(
				{ kind: 'url', url: 'https://x.example/feed' },
				{ contentType: 'application/rss+xml' },
				kinds
			)
		).toEqual( { format: 'xml', confirm: false } );
	} );

	it( 'ignores a form format that is not one of the wizard’s', () => {
		expect(
			formatOfSource(
				{ kind: 'odd', config: { path: 'a.json' } },
				undefined,
				[ { kind: 'odd', form: { format: 'pdf', fields: [] } } ]
			)
		).toEqual( { format: 'json', confirm: true } );
	} );
} );
