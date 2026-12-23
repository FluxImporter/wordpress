jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { Wizard } from '../Wizard.jsx';

// As in Wizard.test.jsx: jsdom is slow on the focus rules with `:has()`, which no test reads.
const insertRule = window.CSSStyleSheet.prototype.insertRule;
window.CSSStyleSheet.prototype.insertRule = function ( rule, index ) {
	return rule.includes( ':has(' ) ? 0 : insertRule.call( this, rule, index );
};

const NO_ROUTE = { code: 'rest_no_route', data: { status: 404 } };

const SAMPLE = {
	columns: [ { key: 'sku', values: [ 'A1' ] } ],
	records: [ { sku: 'A1' } ],
	more: false,
};

const FILES = {
	id: 's2',
	name: 'Nightly files',
	kind: 'test-files',
	config: {
		host: 'files.example.com',
		path: '/exports/products-*.csv',
		credentials: { password: 'nightly-files-password' },
	},
};

const ROUTES = {
	'GET templates': { items: [], hasMore: false, total: 0 },
	'GET credentials': { items: [], hasMore: false, total: 0 },
	'GET destinations/post-types': {
		success: true,
		data: [ { slug: 'post', label: 'Posts', hierarchical: false } ],
	},
	'GET destinations/taxonomies': { success: true, data: [] },
	'GET sources/kinds': {
		kinds: [
			{
				kind: 'test-files',
				label: 'Test files',
				form: { label: 'Test files', fields: [] },
			},
		],
	},
	'POST sources/s2/fetch': { done: true, changed: true, bytes: 40 },
	'POST sources/s4/fetch': { done: true, changed: true, bytes: 40 },
	'POST sample': SAMPLE,
};

/**
 * Answers apiFetch by "METHOD route"; a route not listed is a 404. Returns the requests made.
 *
 * @param {Object} routes Answers by "METHOD route".
 * @return {Object[]} The requests, `{ key, data }`.
 */
function answer( routes ) {
	const calls = [];
	apiFetch.mockImplementation( ( request ) => {
		const route = request.path.replace( /^\/flux-importer\/v1\//, '' );
		const key = `${ request.method ?? 'GET' } ${ route }`;
		calls.push( { key, data: request.data } );
		return key in routes
			? Promise.resolve( routes[ key ] )
			: Promise.reject( NO_ROUTE );
	} );
	return calls;
}

function sources( items ) {
	return { 'GET sources': { items, hasMore: false, total: items.length } };
}

async function openSaved() {
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=flux-importer&view=new'
	);
	render( <Wizard /> );
	const tab = await screen.findByRole( 'tab', { name: 'Saved source' } );
	// The tab list moves its focus after the click, a tick later.
	await act( async () => {
		fireEvent.click( tab );
		await new Promise( ( resolve ) => setTimeout( resolve, 0 ) );
	} );
}

const blockedBy = () =>
	document.querySelector( '.flux-wizard-header__blocked' )?.textContent ?? '';

beforeEach( () => {
	apiFetch.mockReset();
	window.fluxImporterImports = {
		aiConfigured: false,
		maxUploadBytes: 1048576,
		trashOn: true,
		acf: false,
	};
} );

describe( 'Saved source of every kind', () => {
	it( 'lists every kind, and one whose provider is gone as unavailable', async () => {
		answer( {
			...ROUTES,
			...sources( [
				{ id: 's1', name: 'Feed', url: 'https://example.com/feed.csv' },
				FILES,
				{
					id: 's3',
					name: 'Old SFTP',
					kind: 'sftp',
					config: { host: 'sftp.example.com', path: 'a.csv' },
				},
			] ),
		} );
		await openSaved();

		const rows = ( await screen.findAllByRole( 'row' ) ).slice( 1 );
		expect( rows ).toHaveLength( 3 );
		expect(
			await within( rows[ 1 ] ).findByText(
				'Test files · files.example.com · /exports/products-*.csv'
			)
		).toBeInTheDocument();
		expect(
			within( rows[ 1 ] ).getByRole( 'button', {
				name: 'Use Nightly files',
			} )
		).toBeEnabled();
		expect( rows[ 2 ] ).toHaveTextContent(
			'Unavailable: no active plugin reads “sftp” sources.'
		);
		expect(
			within( rows[ 2 ] ).getByRole( 'button', { name: 'Use Old SFTP' } )
		).toBeDisabled();
	} );

	it( 'lists the presets for a saved source’s own kind', async () => {
		const preset = ( id ) => ( { id, label: id, description: id } );
		const calls = answer( {
			...ROUTES,
			...sources( [ FILES ] ),
			'GET presets': { items: [ preset( 'ghost' ) ] },
			'GET presets?sourceKind=test-files': {
				items: [ preset( 'rss' ) ],
			},
		} );
		await openSaved();

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Use Nightly files' } )
		);

		expect(
			await screen.findByRole( 'option', { name: 'rss' } )
		).toBeInTheDocument();
		expect( calls.map( ( c ) => c.key ) ).toContain(
			'GET presets?sourceKind=test-files'
		);
		expect( screen.queryByRole( 'option', { name: 'ghost' } ) ).toBeNull();
	} );

	it( 'fetches a connector source, proposes the format from its extension and waits for a yes', async () => {
		const calls = answer( { ...ROUTES, ...sources( [ FILES ] ) } );
		await openSaved();

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Use Nightly files' } )
		);

		expect(
			await screen.findByText(
				/The file is read as CSV, from its extension\. Is that its format\?/
			)
		).toBeInTheDocument();
		expect( calls.map( ( c ) => c.key ) ).toContain(
			'POST sources/s2/fetch'
		);
		await waitFor( () =>
			expect(
				calls.find( ( c ) => 'POST sample' === c.key )?.data
			).toEqual( { sourceId: 's2', source: { format: 'csv' } } )
		);
		await screen.findByRole( 'cell', { name: 'sku' } );
		expect( blockedBy() ).toBe( 'Confirm the format' );
		expect(
			screen.getByRole( 'button', { name: 'Next: Map' } )
		).toBeDisabled();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Yes, it is CSV' } )
		);

		expect( screen.queryByText( /Is that its format\?/ ) ).toBeNull();
		fireEvent.click( screen.getByRole( 'button', { name: 'Next: Map' } ) );
		expect(
			await screen.findByRole( 'heading', { level: 2, name: 'Map' } )
		).toBeInTheDocument();
	} );

	it( 'asks for a format a path does not name, and choosing one answers it', async () => {
		const calls = answer( {
			...ROUTES,
			...sources( [
				{
					...FILES,
					id: 's4',
					name: 'Plain',
					config: { ...FILES.config, path: 'exports/latest' },
				},
			] ),
		} );
		await openSaved();

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Use Plain' } )
		);

		expect(
			await screen.findByText(
				/The file's name doesn't say its format, so it is read as CSV\./
			)
		).toBeInTheDocument();
		fireEvent.change( screen.getByRole( 'combobox', { name: 'Format' } ), {
			target: { value: 'jsonl' },
		} );

		expect( screen.queryByText( /Is that its format\?/ ) ).toBeNull();
		await waitFor( () =>
			expect(
				calls.filter( ( c ) => 'POST sample' === c.key ).at( -1 )?.data
			).toEqual( { sourceId: 's4', source: { format: 'jsonl' } } )
		);
		await screen.findByRole( 'cell', { name: 'sku' } );
		expect( blockedBy() ).toBe( '' );
	} );

	it( 'reads an API connector’s source in its form’s format, keys it on the hinted key and maps a dotted key', async () => {
		const calls = answer( {
			...ROUTES,
			...sources( [
				{
					id: 's6',
					name: 'Stock base',
					kind: 'records',
					config: {
						base: 'appA',
						credentials: { token: 'stock-token' },
					},
				},
			] ),
			'GET sources/kinds': {
				kinds: [
					{
						kind: 'records',
						label: 'Records',
						form: {
							label: 'Records',
							format: 'jsonl',
							suggest: { key: '_id', referenceMatch: 'key' },
							fields: [],
						},
					},
				],
			},
			'POST sources/s6/fetch': { done: true, changed: true, bytes: 40 },
			'POST sample': {
				columns: [
					{ key: 'id', values: [ 7 ] },
					{ key: '_id', values: [ 'rec1' ] },
					{ key: '`Post.Title`', values: [ 'Lamp' ] },
				],
				records: [ { id: 7, _id: 'rec1', 'Post.Title': 'Lamp' } ],
				more: false,
			},
		} );
		await openSaved();

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Use Stock base' } )
		);
		await screen.findByRole( 'cell', { name: '_id' } );

		expect( screen.queryByText( /Is that its format\?/ ) ).toBeNull();
		expect(
			screen.getByRole( 'combobox', { name: 'Format' } )
		).toHaveValue( 'jsonl' );
		expect(
			calls.find( ( c ) => 'POST sample' === c.key )?.data?.source
		).toEqual( { format: 'jsonl' } );

		fireEvent.click( screen.getByRole( 'button', { name: 'Next: Map' } ) );
		await screen.findByText( /Suggestions by name matching/ );
		expect(
			screen.getByRole( 'combobox', { name: 'Value for Key' } )
		).toHaveValue( '_id' );
		expect(
			screen.getByRole( 'combobox', { name: 'Value for Title' } )
		).toHaveValue( '`Post.Title`' );
	} );

	it( 'asks nothing for a URL source', async () => {
		answer( {
			...ROUTES,
			...sources( [
				{
					id: 's1',
					name: 'Feed',
					url: 'https://example.com/feed.jsonl',
				},
			] ),
			'POST sources/s1/fetch': { done: true, changed: true, bytes: 40 },
		} );
		await openSaved();

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Use Feed' } )
		);
		await screen.findByRole( 'cell', { name: 'sku' } );

		expect( screen.queryByText( /Is that its format\?/ ) ).toBeNull();
		expect(
			screen.getByRole( 'combobox', { name: 'Format' } )
		).toHaveValue( 'jsonl' );
	} );

	it( "reads a URL source whose address names no format in the format its server named (Flux Relay's JSON Lines)", async () => {
		const calls = answer( {
			...ROUTES,
			...sources( [
				{
					id: 's5',
					name: 'Relay products',
					url: 'https://relay.example.com/v1/sources/products',
					credential: 'relay-products-token',
				},
			] ),
			'POST sources/s5/fetch': {
				done: true,
				changed: true,
				bytes: 40,
				contentType: 'application/jsonl',
			},
		} );
		await openSaved();

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Use Relay products' } )
		);
		await screen.findByRole( 'cell', { name: 'sku' } );

		expect( screen.queryByText( /Is that its format\?/ ) ).toBeNull();
		expect(
			screen.getByRole( 'combobox', { name: 'Format' } )
		).toHaveValue( 'jsonl' );
		expect(
			calls.find( ( c ) => 'POST sample' === c.key )?.data?.source
		).toEqual( expect.objectContaining( { format: 'jsonl' } ) );
	} );

	it( 'says when the kinds could not be loaded', async () => {
		answer( {
			...ROUTES,
			...sources( [ FILES ] ),
			'GET sources/kinds': undefined,
		} );
		await openSaved();

		expect(
			await screen.findByText(
				"Source kinds could not be loaded, so a connector source whose plugin is inactive can't be told apart here."
			)
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Use Nightly files' } )
		).toBeEnabled();
	} );
} );
