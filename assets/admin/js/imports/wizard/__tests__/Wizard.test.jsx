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
import { axe, toHaveNoViolations } from 'jest-axe';
import { Wizard } from '../Wizard.jsx';

expect.extend( toHaveNoViolations );

// jsdom's selector engine takes tens of milliseconds per element on the `:has()` rules
// @wordpress/components inserts (InputBase's focus ring), and role queries and axe read the computed
// style of every element: a Map step of 15 selects then takes half a minute per axe run. Those rules
// only style focus, which these tests never read, so they are left out of the test document.
const insertRule = window.CSSStyleSheet.prototype.insertRule;
window.CSSStyleSheet.prototype.insertRule = function ( rule, index ) {
	return rule.includes( ':has(' ) ? 0 : insertRule.call( this, rule, index );
};

const NO_ROUTE = { code: 'rest_no_route', data: { status: 404 } };

const POST_TYPES = {
	success: true,
	data: [
		{ slug: 'post', label: 'Posts', hierarchical: false },
		{ slug: 'page', label: 'Pages', hierarchical: true },
	],
};
const TAXONOMIES = {
	success: true,
	data: [
		{
			slug: 'category',
			label: 'Categories',
			hierarchical: true,
			post_types: [ 'post' ],
		},
	],
};

function sample( keys, rows ) {
	return {
		columns: keys.map( ( key, i ) => ( {
			key,
			values: rows.map( ( r ) => r[ i ] ),
		} ) ),
		records: rows.map( ( r ) =>
			Object.fromEntries( keys.map( ( k, i ) => [ k, r[ i ] ] ) )
		),
		more: false,
	};
}

const CSV_SAMPLE = sample(
	[ 'sku', 'name', 'password' ],
	[
		[ 'A1', 'Lamp', 'hunter2' ],
		[ 'A2', 'Clock', 'swordfish' ],
	]
);

/**
 * Answers apiFetch by "METHOD route" (`POST jobs/11/run`); a function gets the request. A route
 * not listed is the 404 of a route that does not exist. Returns the requests made.
 *
 * @param {Object} routes Answers by "METHOD route".
 * @return {Object[]} The requests, `{ key, data }`.
 */
function answer( routes ) {
	const calls = [];
	apiFetch.mockImplementation( ( request ) => {
		const route = request.path.replace( /^\/flux-importer\/v1\//, '' );
		const key = `${ request.method ?? 'GET' } ${ route }`;
		calls.push( { key, data: request.data, body: request.body } );
		const found = key in routes ? key : key.replace( /\?.*$/, '' ) + '?*';
		if ( ! ( found in routes ) ) {
			return Promise.reject( NO_ROUTE );
		}
		const value = routes[ found ];
		return 'function' === typeof value
			? value( request )
			: Promise.resolve( value );
	} );
	return calls;
}

const BASE_ROUTES = {
	'GET templates': { items: [], hasMore: false, total: 0 },
	'GET sources': { items: [], hasMore: false, total: 0 },
	'GET credentials': { items: [], hasMore: false, total: 0 },
	'GET destinations/post-types': POST_TYPES,
	'GET destinations/taxonomies': TAXONOMIES,
	'POST files': {
		success: true,
		data: { id: 7, name: 'products.csv', size: 40 },
	},
	'POST sample': CSV_SAMPLE,
};

function dryRun( fields = {} ) {
	return {
		id: 11,
		kind: 'import',
		status: 'created',
		dryRun: true,
		templateId: '',
		templateName: null,
		counters: {},
		read: 0,
		recordTotal: null,
		...fields,
	};
}

const PLAN = {
	items: [
		{
			seq: 0,
			sourceKey: 'A1',
			action: 'create',
			status: 'created',
			changes: [ { field: 'post_title', before: null, after: 'Lamp' } ],
		},
	],
	hasMore: false,
	total: 1,
};

function runRoutes( extra = {} ) {
	return {
		...BASE_ROUTES,
		'POST jobs': dryRun(),
		'POST jobs/11/run': {
			...dryRun( {
				status: 'completed',
				read: 2,
				counters: { created: 2 },
			} ),
			more: false,
		},
		'GET jobs/11/records?*': PLAN,
		'POST jobs/11/start': {
			...dryRun( { id: 12, dryRun: false, recordTotal: 2 } ),
		},
		'POST jobs/12/run': {
			...dryRun( {
				id: 12,
				dryRun: false,
				status: 'completed',
				read: 2,
				recordTotal: 2,
				counters: { created: 2 },
			} ),
			more: false,
		},
		...extra,
	};
}

function open( search = '?page=flux-importer&view=new' ) {
	window.history.replaceState( null, '', `/wp-admin/admin.php${ search }` );
	return render( <Wizard /> );
}

async function upload( name = 'products.csv', text = 'sku,name\nA1,Lamp\n' ) {
	const input = await screen.findByLabelText( 'Choose a file' );
	const file = new window.File( [ text ], name, { type: 'text/csv' } );
	await act( async () => {
		fireEvent.change( input, { target: { files: [ file ] } } );
	} );
}

function next( name ) {
	const button = screen.getByRole( 'button', { name } );
	expect( button ).toBeEnabled();
	fireEvent.click( button );
}

async function toMap() {
	await upload();
	await screen.findByRole( 'cell', { name: 'sku' } );
	next( 'Next: Map' );
	await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
	await screen.findByText( /Suggestions by name matching/ );
}

function rowSelect( field ) {
	return screen.getByRole( 'combobox', { name: `Value for ${ field }` } );
}

beforeEach( () => {
	apiFetch.mockReset();
	window.fluxImporterImports = {
		aiConfigured: false,
		maxUploadBytes: 1048576,
		trashOn: true,
		acf: false,
	};
} );

describe( 'New import wizard', () => {
	it( 'walks Source Map Preview Run', async () => {
		const calls = answer( runRoutes() );
		open();

		expect(
			screen.getByRole( 'heading', { level: 1, name: 'New import' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { level: 2, name: 'Source' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Next: Map' } )
		).toBeDisabled();
		expect(
			screen.getByText( 'Choose the data to import' )
		).toBeInTheDocument();

		await toMap();
		// Name matching fills the Key and the Title.
		expect( rowSelect( 'Key' ) ).toHaveValue( 'sku' );
		expect( rowSelect( 'Title' ) ).toHaveValue( 'name' );
		expect( screen.getByText( /2 of \d+ fields mapped\./ ) ).toBeVisible();

		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		const create = calls.find( ( c ) => 'POST jobs' === c.key );
		expect( create.data ).toMatchObject( {
			fileId: 7,
			dryRun: true,
			origin: 'wizard',
			publish: true,
			template: {
				version: 1,
				source: { format: 'csv' },
				target: { entity: 'post', postType: 'post' },
				key: { from: 'sku' },
				fields: { post_title: { type: 'text', from: 'name' } },
			},
		} );
		expect( create.data.templateId ).toBeUndefined();
		expect(
			await screen.findByText( 'Lamp', { exact: false } )
		).toBeVisible();
		expect(
			screen.getByText( 'Entries will be published.' )
		).toBeInTheDocument();

		next( 'Run import' );
		await screen.findByText( 'Import complete.' );
		expect( screen.getByRole( 'heading', { level: 2, name: 'Run' } ) );
		expect(
			screen.getByText(
				( _, el ) =>
					'P' === el?.tagName && '2 created' === el.textContent
			)
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'View the entries' } )
		).toHaveAttribute( 'href', 'edit.php?post_type=post' );
		expect(
			screen.getByRole( 'link', { name: 'See all imports' } )
		).toHaveAttribute( 'href', 'admin.php?page=flux-importer' );
		expect( calls.map( ( c ) => c.key ) ).toContain( 'POST jobs/11/start' );
		// Parity slice 12: the log downloads; nothing failed, so no failed records' log.
		expect(
			screen.getByRole( 'button', { name: 'Download log' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Download failed records' } )
		).not.toBeInTheDocument();
	} );

	it( 'shows the warnings the import was created with (connectors.md D49)', async () => {
		answer(
			runRoutes( {
				'POST jobs/12/run': {
					...dryRun( {
						id: 12,
						dryRun: false,
						status: 'completed',
						read: 2,
						recordTotal: 2,
						counters: { created: 2 },
						warnings: [
							'Collection prints has more than 250 products',
						],
					} ),
					more: false,
				},
			} )
		);
		open();
		await toMap();
		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		next( 'Run import' );
		await screen.findByText( 'Import complete.' );
		expect(
			screen.getByText( 'Collection prints has more than 250 products' )
		).toBeInTheDocument();
	} );

	it( 'downloads the log of the import it ran', async () => {
		const calls = answer(
			runRoutes( {
				'POST jobs/12/run': {
					...dryRun( {
						id: 12,
						dryRun: false,
						status: 'completed',
						read: 2,
						recordTotal: 2,
						counters: { created: 1, failed: 1 },
					} ),
					more: false,
				},
				'GET jobs/12/log.csv?*': {
					headers: {
						get: ( header ) =>
							( {
								'content-disposition':
									'attachment; filename="fluximporter-12.csv"',
								'x-flux-log-rows': '1',
							} )[ header.toLowerCase() ] ?? null,
					},
					text: () => Promise.resolve( 'record\r\n2,failed\r\n' ),
				},
			} )
		);
		const created = URL.createObjectURL;
		const revoked = URL.revokeObjectURL;
		URL.createObjectURL = jest.fn( () => 'blob:log' );
		URL.revokeObjectURL = jest.fn();
		const clicked = [];
		const click = jest
			.spyOn( window.HTMLAnchorElement.prototype, 'click' )
			.mockImplementation( function () {
				clicked.push( this.download );
			} );
		try {
			open();
			await toMap();
			next( 'Next: Preview' );
			await screen.findByText(
				'Dry run of 2 records. Nothing is written yet.'
			);
			next( 'Run import' );
			await screen.findByText( 'Import complete.' );

			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Download failed records',
				} )
			);
			await waitFor( () =>
				expect( clicked ).toEqual( [ 'fluximporter-12.csv' ] )
			);
			const asked = calls.filter( ( c ) => c.key.includes( 'log.csv' ) );
			expect( asked.map( ( c ) => c.key ) ).toEqual( [
				'GET jobs/12/log.csv?status=failed',
			] );
			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/flux-importer/v1/jobs/12/log.csv?status=failed',
				parse: false,
			} );
		} finally {
			click.mockRestore();
			URL.createObjectURL = created;
			URL.revokeObjectURL = revoked;
		}
	} );

	it( 'discards the dry run when the mapping changes', async () => {
		let made = 0;
		const calls = answer(
			runRoutes( {
				'POST jobs': () => {
					made += 1;
					return Promise.resolve( dryRun( { id: 10 + made } ) );
				},
				'POST jobs/12/run': {
					...dryRun( {
						id: 12,
						status: 'completed',
						read: 2,
						counters: { created: 2 },
					} ),
					more: false,
				},
				'GET jobs/12/records?*': PLAN,
				'POST jobs/12/start': dryRun( { id: 13, dryRun: false } ),
				'POST jobs/13/run': {
					...dryRun( {
						id: 13,
						dryRun: false,
						status: 'completed',
						read: 2,
						counters: { created: 2 },
					} ),
					more: false,
				},
			} )
		);
		open();
		await toMap();
		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Back to Map' } )
		);
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		fireEvent.change( rowSelect( 'Excerpt' ), {
			target: { value: 'sku' },
		} );
		// The dry run is gone: Preview is no longer reached from the step bar.
		expect(
			within(
				screen.getByRole( 'navigation', { name: 'Steps' } )
			).queryByRole( 'button', { name: /Preview/ } )
		).toBeNull();

		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		const creates = calls.filter( ( c ) => 'POST jobs' === c.key );
		expect( creates ).toHaveLength( 2 );
		expect( creates[ 1 ].data.template.fields.post_excerpt ).toEqual( {
			type: 'text',
			from: 'sku',
		} );

		next( 'Run import' );
		await screen.findByText( 'Import complete.' );
		const starts = calls.filter( ( c ) => c.key.endsWith( '/start' ) );
		expect( starts.map( ( c ) => c.key ) ).toEqual( [
			'POST jobs/12/start',
		] );
	} );

	it( 'Run import is disabled until a dry run finished with a record', async () => {
		let finish;
		answer(
			runRoutes( {
				'POST jobs/11/run': () =>
					new Promise( ( resolve ) => {
						finish = resolve;
					} ),
			} )
		);
		open();
		await toMap();
		next( 'Next: Preview' );

		await screen.findByText( /Checking every record/ );
		expect(
			screen.getByRole( 'button', { name: 'Run import' } )
		).toBeDisabled();
		expect(
			screen.getByText( 'Wait for the dry run to finish.' )
		).toBeInTheDocument();

		await act( async () => {
			finish( {
				...dryRun( { status: 'completed', read: 0 } ),
				more: false,
			} );
		} );
		await screen.findByText(
			'Nothing to import: the source has no records the import can read.'
		);
		expect(
			screen.getByRole( 'button', { name: 'Run import' } )
		).toBeDisabled();
	} );

	it( 'opens an EmDash template in Map with fields to re-map', async () => {
		const emdash = {
			id: 't9',
			name: 'Posts from EmDash',
			description: '',
			revision: 1,
			needsRemap: true,
			template: {
				version: 1,
				source: { format: 'csv' },
				key: { from: 'sku' },
				fields: { title: { type: 'text', from: 'name' } },
				rules: { owner: 'emdash-posts' },
			},
			remap: {
				target: true,
				fields: [ { key: 'title', type: 'text', reason: 'remap' } ],
				taxonomies: [],
				updateFields: null,
			},
		};
		const calls = answer(
			runRoutes( {
				'GET templates': {
					items: [
						{
							id: 't9',
							name: 'Posts from EmDash',
							needsRemap: true,
							target: null,
						},
					],
					hasMore: false,
					total: 1,
				},
				'GET templates/t9': emdash,
				'PATCH templates/t9': ( request ) =>
					Promise.resolve( {
						template: {
							...emdash,
							revision: 2,
							needsRemap: false,
							remap: null,
							template: request.data.template,
						},
						check: { problems: [], warnings: [] },
					} ),
			} )
		);
		open( '?page=flux-importer&view=new&template=t9' );
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );

		const picker = await screen.findByRole( 'combobox', {
			name: 'Saved template',
		} );
		await waitFor( () => expect( picker ).toHaveValue( 't9' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Load template' } )
		);

		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		const remap = screen.getByRole( 'group', {
			name: 'Fields to re-map',
		} );
		// The template's target is asked first: nothing stands in for it.
		const importAs = within( remap ).getByRole( 'combobox', {
			name: 'Import as',
		} );
		expect( importAs ).toHaveValue( '' );
		expect(
			screen.getAllByRole( 'combobox', { name: 'Import as' } )
		).toHaveLength( 1 );
		expect(
			screen.getByRole( 'button', { name: 'Next: Preview' } )
		).toBeDisabled();
		expect(
			screen.getByText( 'Choose what each record becomes' )
		).toBeInTheDocument();
		fireEvent.change( importAs, { target: { value: 'post:page' } } );

		const title = within( remap ).getByRole( 'combobox', {
			name: 'title (text)',
		} );
		expect(
			screen.getByRole( 'button', { name: 'Next: Preview' } )
		).toBeDisabled();
		expect(
			screen.getByText( 'Choose a WordPress field for title' )
		).toBeInTheDocument();

		fireEvent.change( title, { target: { value: 'post_title' } } );
		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);

		const patch = calls.find( ( c ) => 'PATCH templates/t9' === c.key );
		expect( patch.data.revision ).toBe( 1 );
		expect( patch.data.template.target ).toEqual( {
			entity: 'post',
			postType: 'page',
		} );
		expect( patch.data.template.fields ).toEqual( {
			post_title: { type: 'text', from: 'name' },
		} );
		const create = calls.find( ( c ) => 'POST jobs' === c.key );
		expect( create.data.templateId ).toBe( 't9' );
		expect( create.data.template ).toBeUndefined();
	} );

	it( 'runs a saved template on the data already read', async () => {
		const saved = {
			id: 't3',
			name: 'Products',
			revision: 4,
			needsRemap: false,
			remap: null,
			template: {
				version: 1,
				source: { format: 'csv' },
				target: { entity: 'post', postType: 'post' },
				key: { from: 'sku' },
				fields: { post_title: { type: 'text', from: 'name' } },
				rules: { owner: 'products' },
			},
		};
		const calls = answer(
			runRoutes( {
				'GET templates': {
					items: [
						{ id: 't3', name: 'Products', needsRemap: false },
					],
					hasMore: false,
					total: 1,
				},
				'GET templates/t3': saved,
			} )
		);
		open( '?page=flux-importer&view=new&template=t3' );
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		const picker = await screen.findByRole( 'combobox', {
			name: 'Saved template',
		} );
		await waitFor( () => expect( picker ).toHaveValue( 't3' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Load template' } )
		);

		// The same data, read again with the template's settings, then straight to Preview.
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		expect( calls.filter( ( c ) => 'POST sample' === c.key ) ).toHaveLength(
			2
		);
		const create = calls.find( ( c ) => 'POST jobs' === c.key );
		expect( create.data.templateId ).toBe( 't3' );
		expect( create.data.template ).toBeUndefined();
	} );

	it( 'gives a template saved as new its own owner', async () => {
		const saved = {
			id: 't3',
			name: 'Products',
			revision: 4,
			needsRemap: false,
			remap: null,
			template: {
				version: 1,
				source: { format: 'csv' },
				target: { entity: 'post', postType: 'post' },
				key: { from: 'sku' },
				fields: { post_title: { type: 'text', from: 'name' } },
				rules: { owner: 'products' },
			},
		};
		const calls = answer(
			runRoutes( {
				'GET templates': {
					items: [
						{ id: 't3', name: 'Products', needsRemap: false },
					],
					hasMore: false,
					total: 1,
				},
				'GET templates/t3': saved,
				'POST templates': ( request ) =>
					Promise.resolve( {
						template: {
							...saved,
							id: 't4',
							name: request.data.name,
							revision: 1,
							template: request.data.template,
						},
						check: { problems: [], warnings: [] },
					} ),
			} )
		);
		open( '?page=flux-importer&view=new&template=t3' );
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		const picker = await screen.findByRole( 'combobox', {
			name: 'Saved template',
		} );
		await waitFor( () => expect( picker ).toHaveValue( 't3' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Load template' } )
		);
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Back to Map' } )
		);
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		fireEvent.change( rowSelect( 'Excerpt' ), {
			target: { value: 'sku' },
		} );
		fireEvent.click(
			screen.getByRole( 'radio', { name: 'Save as a new template' } )
		);
		fireEvent.change(
			screen.getByRole( 'textbox', { name: 'Template name' } ),
			{ target: { value: 'Products copy' } }
		);
		next( 'Next: Preview' );
		await waitFor( () =>
			expect(
				calls.filter( ( c ) => 'POST templates' === c.key )
			).toHaveLength( 1 )
		);
		expect(
			calls.find( ( c ) => 'POST templates' === c.key ).data.template
				.rules.owner
		).toBe( 'products-copy' );
	} );

	it( 'lays the AI suggestions over name matching and says what was dropped', async () => {
		window.fluxImporterImports.aiConfigured = true;
		const calls = answer(
			runRoutes( {
				'POST ai/suggest-mappings': {
					success: true,
					data: {
						method: 'ai',
						ai: { available: true, provider: 'anthropic' },
						key: null,
						slug: null,
						fields: [
							{
								field: 'post_excerpt',
								from: 'name',
								confidence: 0.9,
								rationale: 'Fits.',
								origin: 'ai',
								mapping: 'text',
							},
						],
						template: {
							fields: {
								post_excerpt: { type: 'text', from: 'name' },
							},
						},
						warnings: [ { code: 'ai_unknown_field', count: 1 } ],
						sent: { records: 2, keys: 3, fields: 7, bytes: 900 },
					},
				},
			} )
		);
		open();
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		next( 'Next: Map' );

		await screen.findByText( 'Suggestions by AI and name matching.' );
		expect( rowSelect( 'Excerpt' ) ).toHaveValue( 'name' );
		// Name matching gave Title the key the AI took, so Title drops it.
		expect( rowSelect( 'Title' ) ).toHaveValue( '' );
		expect( rowSelect( 'Key' ) ).toHaveValue( 'sku' );
		expect(
			screen.getByText(
				'1 AI suggestion named a field that does not exist and was dropped.'
			)
		).toBeInTheDocument();
		const body = calls.find(
			( c ) => 'POST ai/suggest-mappings' === c.key
		).data;
		expect( body.key_column ).toBe( 'sku' );
		expect( body.target ).toEqual( { entity: 'post', postType: 'post' } );
		expect( body.template.fields ).toEqual( {} );
		expect( body.sample.keys ).toEqual( [ 'sku', 'name', 'password' ] );
		expect( body.sample.records ).toHaveLength( 2 );
	} );

	it( 'keeps name matching when the AI provider fails, and says why', async () => {
		window.fluxImporterImports.aiConfigured = true;
		answer(
			runRoutes( {
				'POST ai/suggest-mappings': {
					success: true,
					data: {
						method: 'fallback',
						ai: { available: true, provider: 'anthropic' },
						key: null,
						slug: null,
						fields: [],
						template: { fields: {} },
						warnings: [ { code: 'ai_auth_failed' } ],
						sent: { records: 2, keys: 3, fields: 7, bytes: 900 },
					},
				},
			} )
		);
		open();
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		next( 'Next: Map' );

		await screen.findByText(
			'The AI provider refused the key, so only name matching was used.'
		);
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			/^Suggestions by name matching\.$/
		);
		expect( rowSelect( 'Title' ) ).toHaveValue( 'name' );
	} );

	it( 'ends the suggestions by name when Map is left while the AI answers', async () => {
		window.fluxImporterImports.aiConfigured = true;
		const calls = answer(
			runRoutes( {
				'POST ai/suggest-mappings': () => new Promise( () => {} ),
			} )
		);
		open();
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		next( 'Next: Map' );
		await screen.findByText( /Asking the AI provider for suggestions/ );

		fireEvent.click( screen.getByRole( 'button', { name: 'Back' } ) );
		await screen.findByRole( 'heading', { level: 2, name: 'Source' } );
		next( 'Next: Map' );
		await screen.findByText( /Suggestions by name matching\./ );
		expect(
			screen.getByRole( 'button', { name: 'Next: Preview' } )
		).toBeEnabled();
		expect(
			screen.getByRole( 'button', { name: 'Ask again' } )
		).toBeInTheDocument();
		expect(
			calls.filter( ( c ) => 'POST ai/suggest-mappings' === c.key )
		).toHaveLength( 1 );
	} );

	it( 'tries a failed dry run again', async () => {
		let steps = 0;
		const calls = answer(
			runRoutes( {
				'POST jobs/11/run': () => {
					steps += 1;
					return Promise.resolve(
						1 === steps
							? {
									...dryRun( {
										status: 'failed',
										read: 1,
										error: {
											code: 'source_error',
											message: 'The feed did not answer.',
										},
									} ),
									more: false,
							  }
							: {
									...dryRun( {
										status: 'completed',
										read: 2,
										counters: { created: 2 },
									} ),
									more: false,
							  }
					);
				},
				'POST jobs/11/resume': dryRun( { status: 'running', read: 1 } ),
			} )
		);
		open();
		await toMap();
		next( 'Next: Preview' );

		await screen.findByText( 'The feed did not answer.' );
		expect(
			screen.getByText(
				'The dry run failed after 1 record. Nothing is written.'
			)
		).toBeInTheDocument();
		expect( screen.queryByText( 'No changes' ) ).toBeNull();
		expect(
			screen.getByRole( 'button', { name: 'Run import' } )
		).toBeDisabled();

		fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		expect(
			calls.filter( ( c ) => 'POST jobs/11/resume' === c.key )
		).toHaveLength( 1 );
		expect( calls.filter( ( c ) => 'POST jobs' === c.key ) ).toHaveLength(
			1
		);
		expect(
			screen.getByRole( 'button', { name: 'Run import' } )
		).toBeEnabled();
	} );

	it( 'sends Fail when fewer than N records with the dry run, which reports too few', async () => {
		const calls = answer(
			runRoutes( {
				'POST jobs/11/run': {
					...dryRun( {
						status: 'failed',
						read: 0,
						minRecords: 50,
						error: {
							code: 'TOO_FEW_RECORDS',
							message:
								'The source has 2 records; this import needs at least 50',
						},
					} ),
					more: false,
				},
			} )
		);
		open();
		await toMap();
		const field = screen.getByRole( 'spinbutton', {
			name: 'Fail this run when the source has fewer than this many records',
		} );
		expect( field ).toHaveValue( null );
		expect(
			screen.getByText(
				"Optional, from 1 to 1,000,000. Below it the run imports and removes nothing. It isn't saved with the template: for scheduled runs, set it on the schedule."
			)
		).toBeInTheDocument();
		fireEvent.change( field, { target: { value: '0' } } );
		expect(
			screen.getAllByText( 'Enter a whole number from 1 to 1,000,000.' )
				.length
		).toBeGreaterThan( 0 );
		expect( field ).toHaveAttribute( 'aria-invalid', 'true' );
		expect(
			screen.getByRole( 'button', { name: 'Next: Preview' } )
		).toBeDisabled();

		fireEvent.change( field, { target: { value: '50' } } );
		next( 'Next: Preview' );
		await screen.findByText(
			'The source has 2 records; this import needs at least 50'
		);
		expect(
			calls.find( ( c ) => 'POST jobs' === c.key ).data
		).toMatchObject( { dryRun: true, minRecords: 50 } );
		expect(
			screen.getByText(
				'The source has fewer records than this import needs, so nothing was imported or removed.'
			)
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Try again' } )
		).toBeNull();
		expect(
			screen.getByRole( 'button', { name: 'Run import' } )
		).toBeDisabled();
	} );

	it( 'maps the Published date from a UTC column, never a bare date, and lists no Date', async () => {
		const dated = sample(
			[ 'sku', 'name', 'date', 'date_gmt' ],
			[ [ 'A1', 'Lamp', '2024-03-01 11:30:00', '2024-03-01T09:30:00' ] ]
		);
		const calls = answer( runRoutes( { 'POST sample': dated } ) );
		open();
		await toMap();

		expect(
			screen.queryByRole( 'combobox', { name: 'Value for Date' } )
		).not.toBeInTheDocument();
		expect( rowSelect( 'Published date' ) ).toHaveValue( 'date_gmt' );
		const used = screen
			.getAllByRole( 'combobox', { name: /^Value for / } )
			.map( ( select ) => select.value );
		expect( used ).not.toContain( 'date' );

		// Its details: a date's format and timezone, no output, and the hint for a zoneless value.
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Published date' } )
		);
		expect(
			screen.queryByRole( 'textbox', { name: 'Output format' } )
		).not.toBeInTheDocument();
		expect(
			screen.getByText(
				'These dates have no timezone; they are read as UTC. Choose the source’s timezone.'
			)
		).toBeInTheDocument();
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Timezone' } ),
			{ target: { value: 'UTC' } }
		);
		expect(
			screen.queryByText(
				'These dates have no timezone; they are read as UTC. Choose the source’s timezone.'
			)
		).not.toBeInTheDocument();

		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		const create = calls.find( ( c ) => 'POST jobs' === c.key );
		expect( create.data.template.publishedAt ).toEqual( {
			from: 'date_gmt',
			tz: 'UTC',
		} );
		expect( create.data.template.fields.post_date ).toBeUndefined();
	} );

	it( 'keeps a loaded template’s Date with a note, and blocks it with the Published date', async () => {
		const saved = {
			id: 't9',
			name: 'Dated',
			revision: 1,
			needsRemap: false,
			remap: null,
			template: {
				version: 1,
				source: { format: 'csv' },
				target: { entity: 'post', postType: 'post' },
				key: { from: 'sku' },
				fields: {
					post_title: { type: 'text', from: 'name' },
					post_date: { type: 'date', from: 'name' },
				},
				rules: { owner: 'dated' },
			},
		};
		answer(
			runRoutes( {
				'GET templates': {
					items: [ { id: 't9', name: 'Dated', needsRemap: false } ],
					hasMore: false,
					total: 1,
				},
				'GET templates/t9': saved,
			} )
		);
		open( '?page=flux-importer&view=new&template=t9' );
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		const picker = await screen.findByRole( 'combobox', {
			name: 'Saved template',
		} );
		await waitFor( () => expect( picker ).toHaveValue( 't9' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Load template' } )
		);
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Back to Map' } )
		);
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );

		expect( rowSelect( 'Date' ) ).toHaveValue( 'name' );
		expect(
			screen.getByText(
				'This template writes post_date, which schedules future dates. Published date doesn’t, and it carries over to EmDash.'
			)
		).toBeInTheDocument();
		fireEvent.change( rowSelect( 'Published date' ), {
			target: { value: 'sku' },
		} );
		expect(
			screen.getAllByText(
				'Published date and Date both write the post’s date: map only one of them'
			).length
		).toBeGreaterThan( 0 );
		expect(
			screen.getByRole( 'button', { name: 'Next: Preview' } )
		).toBeDisabled();
	} );

	it( 'suggests no Published date for a column named date', async () => {
		answer(
			runRoutes( {
				'POST sample': sample(
					[ 'sku', 'name', 'date' ],
					[ [ 'A1', 'Lamp', '2024-03-01' ] ]
				),
			} )
		);
		open();
		await toMap();

		expect( rowSelect( 'Published date' ) ).toHaveValue( '' );
		expect(
			screen.queryByRole( 'combobox', { name: 'Value for Date' } )
		).not.toBeInTheDocument();
	} );

	it( 'makes a new dry run for a cancelled one', async () => {
		let made = 0;
		const calls = answer(
			runRoutes( {
				'POST jobs': () => {
					made += 1;
					return Promise.resolve( dryRun( { id: 10 + made } ) );
				},
				'POST jobs/11/run': {
					...dryRun( { status: 'cancelled', read: 0 } ),
					more: false,
				},
				'POST jobs/12/run': {
					...dryRun( {
						id: 12,
						status: 'completed',
						read: 2,
						counters: { created: 2 },
					} ),
					more: false,
				},
				'GET jobs/12/records?*': PLAN,
			} )
		);
		open();
		await toMap();
		next( 'Next: Preview' );

		await screen.findByText(
			'The dry run was cancelled after 0 records. Nothing is written.'
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		expect( calls.filter( ( c ) => 'POST jobs' === c.key ) ).toHaveLength(
			2
		);
		expect( calls.some( ( c ) => c.key.endsWith( '/resume' ) ) ).toBe(
			false
		);
	} );

	it( 'keeps the delimiter on the saved source', async () => {
		const calls = answer(
			runRoutes( {
				'GET sources': {
					items: [
						{
							id: 's1',
							name: 'Feed',
							url: 'https://example.com/feed.csv',
							delimiter: null,
							lastFetch: '2026-12-01T00:00:00Z',
							lastError: null,
						},
					],
					hasMore: false,
					total: 1,
				},
				'POST sources/s1/fetch': { done: true, bytes: 40 },
				'PATCH sources/s1': ( request ) =>
					Promise.resolve( {
						id: 's1',
						name: 'Feed',
						delimiter: request.data.delimiter,
					} ),
			} )
		);
		open();
		fireEvent.click(
			await screen.findByRole( 'tab', { name: 'Saved source' } )
		);
		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Use Feed' } )
		);
		await screen.findByRole( 'cell', { name: 'sku' } );

		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Delimiter' } ),
			{
				target: { value: ';' },
			}
		);
		await waitFor( () =>
			expect(
				calls.filter( ( c ) => 'PATCH sources/s1' === c.key )
			).toHaveLength( 1 )
		);
		expect(
			calls.find( ( c ) => 'PATCH sources/s1' === c.key ).data
		).toEqual( { delimiter: ';' } );

		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Delimiter' } ),
			{
				target: { value: '' },
			}
		);
		await waitFor( () =>
			expect(
				calls.filter( ( c ) => 'PATCH sources/s1' === c.key )
			).toHaveLength( 2 )
		);
		expect(
			calls.filter( ( c ) => 'PATCH sources/s1' === c.key )[ 1 ].data
		).toEqual( { delimiter: null } );
	} );

	it( 'has no axe violations', async () => {
		answer( runRoutes() );
		const { container } = open();
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		let results;
		await act( async () => {
			results = await axe( container );
		} );
		expect( results ).toHaveNoViolations();

		next( 'Next: Map' );
		await screen.findByText( /Suggestions by name matching/ );
		fireEvent.click( screen.getByRole( 'button', { name: 'Title' } ) );
		await act( async () => {
			results = await axe( container );
		} );
		expect( results ).toHaveNoViolations();

		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		await act( async () => {
			results = await axe( container );
		} );
		expect( results ).toHaveNoViolations();

		next( 'Run import' );
		await screen.findByText( 'Import complete.' );
		await act( async () => {
			results = await axe( container );
		} );
		expect( results ).toHaveNoViolations();
	} );

	it( 'has no axe violations while a template is re-mapped', async () => {
		answer(
			runRoutes( {
				'GET templates': {
					items: [
						{ id: 't9', name: 'From EmDash', needsRemap: true },
					],
					hasMore: false,
					total: 1,
				},
				'GET templates/t9': {
					id: 't9',
					name: 'From EmDash',
					revision: 1,
					needsRemap: true,
					template: {
						version: 1,
						source: { format: 'csv' },
						key: { from: 'sku' },
						fields: { title: { type: 'text', from: 'name' } },
					},
					remap: {
						target: true,
						fields: [
							{ key: 'title', type: 'text', reason: 'remap' },
						],
						taxonomies: [],
						updateFields: null,
					},
				},
			} )
		);
		const { container } = open(
			'?page=flux-importer&view=new&template=t9'
		);
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		const picker = await screen.findByRole( 'combobox', {
			name: 'Saved template',
		} );
		await waitFor( () => expect( picker ).toHaveValue( 't9' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Load template' } )
		);
		await screen.findByRole( 'group', { name: 'Fields to re-map' } );
		let results;
		await act( async () => {
			results = await axe( container );
		} );
		expect( results ).toHaveNoViolations();
	} );

	it( 'marks a taken template name', async () => {
		answer(
			runRoutes( {
				'POST templates': () =>
					Promise.reject( {
						code: 'name_taken',
						message: 'A template with this name exists',
						data: { status: 409 },
					} ),
			} )
		);
		open();
		await toMap();
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Save as template' } )
		);
		const name = screen.getByRole( 'textbox', { name: 'Template name' } );
		fireEvent.change( name, { target: { value: 'Products' } } );
		next( 'Next: Preview' );
		await screen.findByText(
			'A template with this name exists. Choose another name.'
		);
		expect( name ).toHaveAttribute( 'aria-invalid', 'true' );
		fireEvent.change( name, { target: { value: 'Products 2' } } );
		expect( name ).not.toHaveAttribute( 'aria-invalid' );
	} );

	it( 'moves focus to the step after the import is cancelled', async () => {
		answer(
			runRoutes( {
				'POST jobs/12/run': () => new Promise( () => {} ),
				'POST jobs/12/cancel': dryRun( {
					id: 12,
					dryRun: false,
					status: 'cancelled',
				} ),
			} )
		);
		open();
		await toMap();
		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		next( 'Run import' );
		// A click focuses the button it lands on; the dialog gives focus back to it on close.
		const cancel = await screen.findByRole( 'button', { name: 'Cancel' } );
		cancel.focus();
		fireEvent.click( cancel );
		const confirm = await screen.findByRole( 'button', {
			name: 'Cancel the import',
		} );
		confirm.focus();
		fireEvent.click( confirm );
		await screen.findByText( /cancelled/i );
		await waitFor( () =>
			expect(
				screen.getByRole( 'heading', { level: 2, name: 'Run' } )
			).toHaveFocus()
		);
	} );
} );

describe( 'New import wizard: Source', () => {
	it( 'accepts an XLSX workbook and refuses other files before uploading', async () => {
		const calls = answer( {
			...BASE_ROUTES,
			'POST files': {
				success: true,
				data: { id: 8, name: 'books.xlsx', size: 4 },
			},
		} );
		open();
		await upload( 'notes.pdf', '%PDF' );
		expect(
			await screen.findByText(
				'Choose a CSV, JSON, JSON Lines, XML or XLSX file.'
			)
		).toBeInTheDocument();
		expect( calls.some( ( c ) => 'POST files' === c.key ) ).toBe( false );

		await upload( 'books.xlsx', 'PK' );
		await screen.findByRole( 'cell', { name: 'sku' } );
		const read = calls.find( ( c ) => 'POST sample' === c.key );
		expect( read.data ).toMatchObject( {
			fileId: 8,
			source: { format: 'xlsx' },
		} );
		expect( screen.getByLabelText( 'Sheet' ) ).toBeInTheDocument();
	} );

	it( 'takes an XPath records path for XML and reads the sample with it', async () => {
		const calls = answer( {
			...BASE_ROUTES,
			'POST files': {
				success: true,
				data: { id: 9, name: 'feed.xml', size: 4 },
			},
		} );
		open();
		await upload( 'feed.xml', '<feed><item/></feed>' );
		const path = await screen.findByLabelText( 'Records path (XPath)' );
		fireEvent.change( path, { target: { value: '/feed/item' } } );
		fireEvent.blur( path );
		await waitFor( () =>
			expect(
				calls.filter( ( c ) => 'POST sample' === c.key ).pop().data
					.source
			).toEqual( { format: 'xml', records: 'feed/item' } )
		);

		fireEvent.change( path, { target: { value: '//item[1]' } } );
		fireEvent.blur( path );
		expect(
			await screen.findByText(
				'Use element names from the root, such as /feed/item.'
			)
		).toBeInTheDocument();
	} );
} );

describe( 'New import wizard: Pages', () => {
	const SAVED = {
		'GET sources': {
			items: [
				{
					id: 's1',
					name: 'Api',
					url: 'https://api.example.com/items.json',
					delimiter: null,
					lastFetch: '2026-12-01T00:00:00Z',
					lastError: null,
				},
			],
			hasMore: false,
			total: 1,
		},
		'POST sources/s1/fetch': { done: true, bytes: 40, pagesRead: 1 },
	};

	async function useSaved() {
		fireEvent.click(
			await screen.findByRole( 'tab', { name: 'Saved source' } )
		);
		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Use Api' } )
		);
		await screen.findByRole( 'cell', { name: 'sku' } );
	}

	function commit( label, value ) {
		const input = screen.getByLabelText( label );
		fireEvent.change( input, { target: { value } } );
		fireEvent.blur( input );
	}

	it( 'pages a saved URL source, and the dry run fetches every page first', async () => {
		const calls = answer( runRoutes( SAVED ) );
		open();
		await useSaved();

		const pages = screen.getByRole( 'group', { name: 'Pages' } );
		const kind = within( pages ).getByRole( 'combobox', {
			name: 'Next page',
		} );
		expect( kind ).toHaveValue( 'none' );
		expect(
			within( kind )
				.getAllByRole( 'option' )
				.map( ( o ) => o.value )
		).toEqual( [ 'none', 'link', 'next', 'page', 'offset' ] );
		const samples = () =>
			calls.filter( ( c ) => 'POST sample' === c.key ).length;
		const before = samples();

		fireEvent.change( kind, { target: { value: 'page' } } );
		expect(
			screen.getByRole( 'textbox', { name: 'Page parameter' } )
		).toHaveValue( 'page' );
		commit( 'Most pages', '0' );
		expect(
			screen.getByText( 'Enter a whole number from 1 to 1,000.' )
		).toBeInTheDocument();
		// Emptied again, it is the default: nothing is wrong any more.
		commit( 'Most pages', '' );
		expect(
			screen.queryByText( 'Enter a whole number from 1 to 1,000.' )
		).not.toBeInTheDocument();
		commit( 'Most pages', '20' );
		// Paging changes what the import fetches, not page 1, the sample.
		expect( samples() ).toBe( before );

		next( 'Next: Map' );
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		await screen.findByText( /Suggestions by name matching/ );
		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		const keys = calls.map( ( c ) => c.key );
		const paged = calls.filter(
			( c ) => 'POST sources/s1/fetch' === c.key
		);
		expect( paged ).toHaveLength( 2 );
		expect( paged[ 1 ].data ).toEqual( {
			source: {
				format: 'json',
				paging: { kind: 'page', param: 'page', maxPages: 20 },
			},
		} );
		expect( keys.lastIndexOf( 'POST sources/s1/fetch' ) ).toBeLessThan(
			keys.indexOf( 'POST jobs' )
		);
		const create = calls.find( ( c ) => 'POST jobs' === c.key );
		expect( create.data ).toMatchObject( {
			sourceId: 's1',
			template: {
				source: {
					format: 'json',
					paging: { kind: 'page', param: 'page', maxPages: 20 },
				},
			},
		} );
	} );

	it( 'says why a paged fetch failed instead of making the dry run', async () => {
		const calls = answer(
			runRoutes( {
				...SAVED,
				'POST sources/s1/fetch': ( request ) =>
					request.data?.source
						? Promise.reject( {
								code: 'TOO_MANY_PAGES',
								message:
									'The feed has more than 100 pages with records',
								data: { status: 413 },
						  } )
						: Promise.resolve( { done: true, bytes: 40 } ),
			} )
		);
		open();
		await useSaved();
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Next page' } ),
			{ target: { value: 'link' } }
		);
		next( 'Next: Map' );
		await screen.findByText( /Suggestions by name matching/ );
		next( 'Next: Preview' );
		expect(
			await screen.findByText(
				// Review M3: a failed fetch happens before any dry run exists.
				'Fetching the pages: The feed has more pages than the template allows. Raise Most pages, or narrow the feed.'
			)
		).toBeInTheDocument();
		expect( calls.map( ( c ) => c.key ) ).not.toContain( 'POST jobs' );
	} );

	it( 'puts the server problems of the paging on their fields, back on Source', async () => {
		answer(
			runRoutes( {
				...SAVED,
				'POST sources/s1/fetch': ( request ) =>
					request.data?.source
						? Promise.reject( {
								code: 'invalid_source',
								message: 'The source block is invalid',
								data: {
									status: 400,
									problems: [
										'source.paging.path: Use dot-separated keys',
									],
								},
						  } )
						: Promise.resolve( { done: true, bytes: 40 } ),
			} )
		);
		open();
		await useSaved();
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Next page' } ),
			{ target: { value: 'next' } }
		);
		next( 'Next: Map' );
		await screen.findByText( /Suggestions by name matching/ );
		next( 'Next: Preview' );

		await screen.findByRole( 'heading', { level: 2, name: 'Source' } );
		const path = screen.getByLabelText( 'Next URL path' );
		expect(
			screen.getByText( 'Use dot-separated keys' )
		).toBeInTheDocument();
		expect( path ).toHaveAttribute( 'aria-invalid', 'true' );
		await waitFor( () => expect( path ).toHaveFocus() );
		expect(
			screen.queryByText( /The data could not be read/ )
		).not.toBeInTheDocument();
	} );

	it( 'shows a field refused before a change of kind as it is again', async () => {
		answer( runRoutes( SAVED ) );
		open();
		await useSaved();
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Next page' } ),
			{ target: { value: 'page' } }
		);
		commit( 'Most pages', '0' );
		expect(
			screen.getByText( 'Enter a whole number from 1 to 1,000.' )
		).toBeInTheDocument();

		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Next page' } ),
			{ target: { value: 'link' } }
		);

		// The template has no maxPages: the field says so, not the refused 0.
		expect( screen.getByLabelText( 'Most pages' ) ).toHaveValue( null );
	} );

	it( 'discards the dry run when the paging changes after Preview', async () => {
		const calls = answer( runRoutes( SAVED ) );
		open();
		await useSaved();
		next( 'Next: Map' );
		await screen.findByText( /Suggestions by name matching/ );
		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		const jobs = () =>
			calls.filter( ( c ) => 'POST jobs' === c.key ).length;
		expect( jobs() ).toBe( 1 );

		fireEvent.click( screen.getByRole( 'button', { name: /Source/ } ) );
		await screen.findByRole( 'heading', { level: 2, name: 'Source' } );
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Next page' } ),
			{ target: { value: 'link' } }
		);
		next( 'Next: Map' );
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		expect( jobs() ).toBe( 2 );
		expect(
			calls.filter( ( c ) => 'POST sources/s1/fetch' === c.key ).pop()
				.data
		).toEqual( { source: { format: 'json', paging: { kind: 'link' } } } );
	} );

	it( 'says a JSON Lines file has no next URL to read', async () => {
		answer( runRoutes( SAVED ) );
		open();
		await useSaved();
		fireEvent.change( screen.getByRole( 'combobox', { name: 'Format' } ), {
			target: { value: 'jsonl' },
		} );
		await screen.findByRole( 'cell', { name: 'sku' } );
		expect(
			screen.getByText(
				'A JSON Lines file has no document to read a next URL from: use the Link header, a page number or an offset.'
			)
		).toBeInTheDocument();
	} );

	it( 'offers no next URL for JSON Lines and no Pages for an upload', async () => {
		answer( runRoutes( SAVED ) );
		open();
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		expect(
			screen.queryByRole( 'group', { name: 'Pages' } )
		).not.toBeInTheDocument();

		await useSaved();
		fireEvent.change( screen.getByRole( 'combobox', { name: 'Format' } ), {
			target: { value: 'jsonl' },
		} );
		await screen.findByRole( 'cell', { name: 'sku' } );
		const kind = await screen.findByRole( 'combobox', {
			name: 'Next page',
		} );
		expect(
			within( kind )
				.getAllByRole( 'option' )
				.map( ( o ) => o.value )
		).toEqual( [ 'none', 'link', 'page', 'offset' ] );
		fireEvent.change( kind, { target: { value: 'offset' } } );
		expect(
			screen.getByRole( 'textbox', { name: 'Offset parameter' } )
		).toHaveValue( 'offset' );
		expect(
			screen.getByRole( 'spinbutton', { name: 'Page size' } )
		).toHaveValue( 100 );
		commit( 'Size parameter', 'offset' );
		expect(
			screen.getByText( 'Use another name than the offset parameter.' )
		).toBeInTheDocument();
		fireEvent.change( screen.getByRole( 'combobox', { name: 'Format' } ), {
			target: { value: 'csv' },
		} );
		await screen.findByRole( 'cell', { name: 'sku' } );
		expect(
			screen.queryByRole( 'group', { name: 'Pages' } )
		).not.toBeInTheDocument();
	} );
} );

describe( 'New import wizard: Map', () => {
	it( 'tells Detect with AI the records path is set and keeps its XML path as typed', async () => {
		window.fluxImporterImports.aiConfigured = true;
		const calls = answer( {
			...BASE_ROUTES,
			'POST files': {
				success: true,
				data: { id: 9, name: 'feed.xml', size: 4 },
			},
			'POST ai/suggest-mappings': {
				success: true,
				data: { mappings: [] },
			},
			'POST ai/detect-setup': {
				success: true,
				data: {
					entity_type: 'post',
					post_type: 'post',
					record_path: '/catalog/item',
					unique_fields: [ 'sku' ],
				},
			},
		} );
		open();
		await upload( 'feed.xml', '<feed><item/></feed>' );
		const path = await screen.findByLabelText( 'Records path (XPath)' );
		fireEvent.change( path, { target: { value: 'feed/item' } } );
		fireEvent.blur( path );
		await screen.findByRole( 'cell', { name: 'sku' } );
		next( 'Next: Map' );
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Detect with AI' } )
		);
		await waitFor( () =>
			expect(
				calls.filter( ( c ) => 'POST sample' === c.key ).pop().data
					.source
			).toEqual( { format: 'xml', records: 'catalog/item' } )
		);
		expect(
			calls.find( ( c ) => 'POST ai/detect-setup' === c.key ).data
				.record_path_set
		).toBe( true );
	} );

	it( 'picks a block layout for the Content and shows its warnings', async () => {
		const calls = answer(
			runRoutes( {
				'GET layouts?*': {
					items: [
						{
							pattern: 'theme/product',
							title: 'Product page',
							kind: 'registered',
							placeholders: [ 'name', 'sku' ],
							images: 0,
							unsupported: { 'core/html': [ 'name' ] },
							partialLinks: { 'core/button': [ 'sku' ] },
							partialImages: {},
							nested: { 'theme/footer': [ 'year' ] },
						},
					],
					hasMore: false,
					total: 1,
				},
			} )
		);
		open();
		await toMap();
		fireEvent.change( rowSelect( 'Content' ), {
			target: { value: '__layout' },
		} );
		const layout = await screen.findByRole( 'combobox', {
			name: 'Block layout',
		} );
		expect(
			calls.some( ( c ) => c.key.startsWith( 'GET layouts?limit=100' ) )
		).toBe( true );
		fireEvent.change( layout, { target: { value: 'theme/product' } } );

		expect(
			screen.getByText( /Placeholders: name, sku/ )
		).toBeInTheDocument();
		expect( screen.getByText( /core\/html/ ) ).toBeInTheDocument();
		expect( screen.getByText( /core\/button/ ) ).toBeInTheDocument();
		expect( screen.getByText( /theme\/footer/ ) ).toBeInTheDocument();

		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		const create = calls.find( ( c ) => 'POST jobs' === c.key );
		expect( create.data.template.fields.post_content ).toEqual( {
			type: 'blocks',
			layout: { pattern: 'theme/product' },
		} );
	} );

	it( 'never shows a mapped password', async () => {
		answer( runRoutes() );
		open();
		await toMap();
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Import as' } ),
			{ target: { value: 'user' } }
		);
		fireEvent.change( rowSelect( 'Password' ), {
			target: { value: 'password' },
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Password' } ) );

		const details = screen.getByRole( 'region', {
			name: 'Details: Password',
		} );
		expect( within( details ).getAllByText( '[set]' ).length ).toBe( 2 );
		expect( screen.queryByText( 'hunter2' ) ).toBeNull();
		expect( screen.queryByText( /swordfish/ ) ).toBeNull();

		// Back on Source, the sample hides it too.
		fireEvent.click( screen.getByRole( 'button', { name: 'Back' } ) );
		await screen.findByRole( 'heading', { level: 2, name: 'Source' } );
		expect( screen.getByRole( 'cell', { name: 'sku' } ) ).toBeVisible();
		expect( screen.queryByText( /hunter2/ ) ).toBeNull();
		expect( screen.queryByText( /swordfish/ ) ).toBeNull();
	} );

	it( 'cancels a dry run the draft dropped while it checked', async () => {
		const calls = answer(
			runRoutes( {
				'POST jobs/11/run': () => new Promise( () => {} ),
				'POST jobs/11/cancel': dryRun( { status: 'cancelled' } ),
			} )
		);
		open();
		await toMap();
		next( 'Next: Preview' );
		await screen.findByText( /Checking every record/ );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Back to Map' } )
		);
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		expect( calls.some( ( c ) => c.key.endsWith( '/cancel' ) ) ).toBe(
			false
		);
		fireEvent.change( rowSelect( 'Excerpt' ), {
			target: { value: 'sku' },
		} );
		await waitFor( () =>
			expect(
				calls.filter( ( c ) => 'POST jobs/11/cancel' === c.key )
			).toHaveLength( 1 )
		);
	} );

	it( 'keeps a hand-made row when a re-map answer moves', async () => {
		answer(
			runRoutes( {
				'GET templates': {
					items: [
						{ id: 't9', name: 'From EmDash', needsRemap: true },
					],
					hasMore: false,
					total: 1,
				},
				'GET templates/t9': {
					id: 't9',
					name: 'From EmDash',
					revision: 1,
					needsRemap: true,
					template: {
						version: 1,
						source: { format: 'csv' },
						key: { from: 'sku' },
						fields: { title: { type: 'text', from: 'name' } },
					},
					remap: {
						target: false,
						fields: [
							{ key: 'title', type: 'text', reason: 'remap' },
						],
						taxonomies: [],
						updateFields: null,
					},
				},
			} )
		);
		open( '?page=flux-importer&view=new&template=t9' );
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		const picker = await screen.findByRole( 'combobox', {
			name: 'Saved template',
		} );
		await waitFor( () => expect( picker ).toHaveValue( 't9' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Load template' } )
		);
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		const remap = screen.getByRole( 'group', {
			name: 'Fields to re-map',
		} );
		fireEvent.change(
			within( remap ).getByRole( 'combobox', { name: 'title (text)' } ),
			{ target: { value: 'post_title' } }
		);
		expect( rowSelect( 'Title' ) ).toHaveValue( 'name' );

		// The Title row changed by hand stays when the answer moves on.
		fireEvent.change( rowSelect( 'Title' ), { target: { value: 'sku' } } );
		fireEvent.change(
			within( remap ).getByRole( 'combobox', { name: 'title (text)' } ),
			{ target: { value: 'post_excerpt' } }
		);
		expect( rowSelect( 'Title' ) ).toHaveValue( 'sku' );
		expect( rowSelect( 'Excerpt' ) ).toHaveValue( 'name' );
	} );

	it( 'waits on Map for the sample a loaded template reads, and reads it once', async () => {
		let reads = 0;
		let release;
		const calls = answer(
			runRoutes( {
				'POST sample': () => {
					reads += 1;
					if ( 1 === reads ) {
						return Promise.resolve( CSV_SAMPLE );
					}
					return new Promise( ( resolve ) => {
						release = () => resolve( CSV_SAMPLE );
					} );
				},
				'GET templates': {
					items: [
						{ id: 't9', name: 'From EmDash', needsRemap: true },
					],
					hasMore: false,
					total: 1,
				},
				'GET templates/t9': {
					id: 't9',
					name: 'From EmDash',
					revision: 1,
					needsRemap: true,
					template: {
						version: 1,
						source: { format: 'csv' },
						key: { from: 'sku' },
						fields: { title: { type: 'text', from: 'name' } },
					},
					remap: {
						target: true,
						fields: [
							{ key: 'title', type: 'text', reason: 'remap' },
						],
						taxonomies: [],
						updateFields: null,
					},
				},
			} )
		);
		open( '?page=flux-importer&view=new&template=t9' );
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		const picker = await screen.findByRole( 'combobox', {
			name: 'Saved template',
		} );
		await waitFor( () => expect( picker ).toHaveValue( 't9' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Load template' } )
		);
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		expect( screen.getByText( 'Reading the sample' ) ).toBeInTheDocument();

		const remap = screen.getByRole( 'group', {
			name: 'Fields to re-map',
		} );
		fireEvent.change(
			within( remap ).getByRole( 'combobox', { name: 'Import as' } ),
			{ target: { value: 'post:post' } }
		);
		fireEvent.change(
			within( remap ).getByRole( 'combobox', { name: 'title (text)' } ),
			{ target: { value: 'post_title' } }
		);
		expect(
			screen.getByRole( 'button', { name: 'Next: Preview' } )
		).toBeDisabled();
		expect( screen.getByText( 'Wait for the sample' ) ).toBeInTheDocument();
		expect( calls.filter( ( c ) => 'POST sample' === c.key ) ).toHaveLength(
			2
		);

		await act( async () => release() );
		expect(
			screen.getByRole( 'button', { name: 'Next: Preview' } )
		).toBeEnabled();
		expect( calls.filter( ( c ) => 'POST sample' === c.key ) ).toHaveLength(
			2
		);
	} );
} );

describe( 'New import wizard: Details settings', () => {
	it( 'writes create, the separator, a number format and the fields to update into the template', async () => {
		const calls = answer(
			runRoutes( {
				'POST sample': sample(
					[ 'sku', 'name', 'category', 'price' ],
					[
						[ 'A1', 'Lamp', 'Lighting;Home', '1.234,50' ],
						[ 'A2', 'Clock', 'Home', '9,90' ],
					]
				),
			} )
		);
		open();
		await toMap();
		expect( rowSelect( 'Categories' ) ).toHaveValue( 'category' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Categories' } ) );
		const categories = screen.getByRole( 'region', {
			name: 'Details: Categories',
		} );
		fireEvent.click(
			within( categories ).getByRole( 'checkbox', {
				name: 'Create missing terms',
			} )
		);
		const separator = within( categories ).getByRole( 'textbox', {
			name: 'Term separator',
		} );
		fireEvent.change( separator, { target: { value: ';' } } );
		fireEvent.blur( separator );

		fireEvent.change(
			screen.getByRole( 'textbox', { name: 'Custom field key' } ),
			{ target: { value: 'price' } }
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a custom field' } )
		);
		fireEvent.change( rowSelect( 'Custom field price' ), {
			target: { value: 'price' },
		} );
		const price = screen.getByRole( 'region', {
			name: 'Details: Custom field price',
		} );
		fireEvent.change(
			within( price ).getByRole( 'combobox', { name: 'Mapping type' } ),
			{ target: { value: 'number' } }
		);
		fireEvent.change(
			within( price ).getByRole( 'combobox', {
				name: 'Decimal separator',
			} ),
			{ target: { value: ',' } }
		);
		fireEvent.change(
			within( price ).getByRole( 'combobox', {
				name: 'Thousands separator',
			} ),
			{ target: { value: '.' } }
		);

		const updates = screen.getByRole( 'group', {
			name: 'Update only these fields',
		} );
		fireEvent.click(
			within( updates ).getByRole( 'checkbox', {
				name: 'Custom field price',
			} )
		);

		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		const { template } = calls.find( ( c ) => 'POST jobs' === c.key ).data;
		expect( template.taxonomies ).toEqual( {
			category: { from: 'category', separator: ';', create: true },
		} );
		expect( template.fields[ 'meta:price' ] ).toEqual( {
			type: 'number',
			from: 'price',
			decimal: ',',
			thousands: '.',
		} );
		expect( template.rules.updateFields ).toEqual( [ 'meta:price' ] );
	} );

	it( 'starts each row with fresh settings, not the refusal of the last one', async () => {
		answer(
			runRoutes( {
				'GET destinations/taxonomies': {
					success: true,
					data: [
						...TAXONOMIES.data,
						{
							slug: 'post_tag',
							label: 'Tags',
							hierarchical: false,
							post_types: [ 'post' ],
						},
					],
				},
				'POST sample': sample(
					[ 'sku', 'name', 'category', 'tags' ],
					[ [ 'A1', 'Lamp', 'Home', 'a,b' ] ]
				),
			} )
		);
		open();
		await toMap();
		fireEvent.click( screen.getByRole( 'button', { name: 'Categories' } ) );
		const term = screen.getByRole( 'textbox', { name: 'Term separator' } );
		fireEvent.change( term, { target: { value: '/' } } );
		fireEvent.blur( term );
		expect( term ).toHaveAttribute( 'aria-invalid', 'true' );

		fireEvent.click( screen.getByRole( 'button', { name: 'Tags' } ) );
		const tags = screen.getByRole( 'region', { name: 'Details: Tags' } );
		const fresh = within( tags ).getByRole( 'textbox', {
			name: 'Term separator',
		} );
		expect( fresh ).toHaveValue( '' );
		expect( fresh ).not.toHaveAttribute( 'aria-invalid' );
	} );

	it( 'has no axe violations in each type’s settings', async () => {
		answer(
			runRoutes( {
				'POST sample': sample(
					[
						'sku',
						'name',
						'category',
						'price',
						'photo',
						'body',
						'colours',
					],
					[
						[
							'A1',
							'Lamp',
							'Home',
							'1,5',
							'https://x.test/a.png',
							'<p>Hi</p>',
							'red,blue',
						],
					]
				),
			} )
		);
		const { container } = open();
		await toMap();
		const audit = async () => {
			let results;
			await act( async () => {
				results = await axe( container );
			} );
			expect( results ).toHaveNoViolations();
		};
		fireEvent.click( screen.getByRole( 'button', { name: 'Categories' } ) );
		await audit();
		fireEvent.change( rowSelect( 'Featured image' ), {
			target: { value: 'photo' },
		} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Featured image' } )
		);
		fireEvent.click( screen.getByRole( 'radio', { name: 'Source key' } ) );
		await audit();
		fireEvent.change( rowSelect( 'Content' ), {
			target: { value: 'body' },
		} );
		fireEvent.click( screen.getByRole( 'button', { name: 'Content' } ) );
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Mapping type' } ),
			{ target: { value: 'portableText' } }
		);
		await audit();
		fireEvent.change(
			screen.getByRole( 'textbox', { name: 'Custom field key' } ),
			{ target: { value: 'colours' } }
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a custom field' } )
		);
		fireEvent.change( rowSelect( 'Custom field colours' ), {
			target: { value: 'colours' },
		} );
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Mapping type' } ),
			{ target: { value: 'multiSelect' } }
		);
		await audit();
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Mapping type' } ),
			{ target: { value: 'number' } }
		);
		await audit();
	}, 30000 );

	it( 'keeps every setting of a loaded template as it was', async () => {
		const fields = {
			post_title: { type: 'text', from: 'name' },
			post_content: {
				type: 'portableText',
				from: 'body',
				format: 'markdown',
				baseUrl: 'https://shop.example.com/',
				images: 'skip',
				imageErrors: 'fail',
				unknownMarkup: 'fail',
				allowedTags: [ 'p', 'a' ],
			},
			post_thumbnail: {
				type: 'image',
				from: 'image',
				alt: { expr: 'name' },
				refresh: true,
			},
			'meta:price': {
				type: 'number',
				from: 'price',
				decimal: ',',
				thousands: ' ',
			},
			'meta:when': {
				type: 'date',
				from: 'when',
				format: 'dd/MM/yyyy',
				tz: 'site',
				output: 'yyyyMMdd',
			},
			'meta:active': {
				type: 'boolean',
				from: 'active',
				true: [ 'ja' ],
				false: [ 'nein' ],
			},
			'meta:colours': {
				type: 'multiSelect',
				from: 'colours',
				map: { rot: 'Red' },
				ignoreCase: false,
				separator: '|',
			},
			'meta:data': { type: 'json', from: 'data', parse: false },
			'meta:sheet': { type: 'file', from: 'sheet', refresh: true },
			'meta:related': {
				type: 'reference',
				from: 'related',
				match: 'slug',
				separator: ';',
			},
		};
		const saved = {
			id: 't9',
			name: 'Everything',
			revision: 2,
			needsRemap: false,
			remap: null,
			template: {
				version: 1,
				source: { format: 'csv' },
				target: { entity: 'post', postType: 'post' },
				key: { from: 'sku' },
				fields,
				taxonomies: {
					category: {
						from: 'cats',
						match: 'label',
						separator: ';',
						hierarchy: '>',
						create: true,
					},
				},
				rules: {
					owner: 'everything',
					mode: 'update',
					updateFields: [ 'meta:price', 'taxonomies.category' ],
				},
			},
		};
		const calls = answer(
			runRoutes( {
				'GET templates': {
					items: [
						{ id: 't9', name: 'Everything', needsRemap: false },
					],
					hasMore: false,
					total: 1,
				},
				'GET templates/t9': saved,
			} )
		);
		open( '?page=flux-importer&view=new&template=t9' );
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		const picker = await screen.findByRole( 'combobox', {
			name: 'Saved template',
		} );
		await waitFor( () => expect( picker ).toHaveValue( 't9' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Load template' } )
		);
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);

		// Back on Map, each row's Details shows its settings; opening them changes nothing.
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Back to Map' } )
		);
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		for ( const label of [
			'Content',
			'Featured image',
			'Custom field price',
			'Custom field when',
			'Custom field active',
			'Custom field colours',
			'Custom field data',
			'Custom field sheet',
			'Custom field related',
			'Categories',
		] ) {
			fireEvent.click( screen.getByRole( 'button', { name: label } ) );
			const details = screen.getByRole( 'region', {
				name: `Details: ${ label }`,
			} );
			for ( const input of within( details ).queryAllByRole(
				'textbox'
			) ) {
				fireEvent.focus( input );
				fireEvent.blur( input );
			}
		}
		const categories = screen.getByRole( 'region', {
			name: 'Details: Categories',
		} );
		expect(
			within( categories ).getByRole( 'checkbox', {
				name: 'Create missing terms',
			} )
		).toBeChecked();
		expect(
			within( categories ).getByRole( 'combobox', {
				name: 'Match terms by',
			} )
		).toHaveValue( 'label' );
		expect(
			within( categories ).getByRole( 'textbox', {
				name: 'Path separator',
			} )
		).toHaveValue( '>' );
		const updates = screen.getByRole( 'group', {
			name: 'Update only these fields',
		} );
		expect(
			within( updates ).getByRole( 'checkbox', { name: 'Categories' } )
		).toBeChecked();
		expect(
			within( updates ).getByRole( 'checkbox', { name: 'Title' } )
		).not.toBeChecked();
		// Nothing changed, so the saved template runs as it is.
		expect( screen.queryByText( 'Changes to the template' ) ).toBeNull();
		expect(
			screen.getByText( 'Runs the saved template Everything.' )
		).toBeInTheDocument();
		expect(
			calls.find( ( c ) => 'POST jobs' === c.key ).data.templateId
		).toBe( 't9' );
	} );
} );

describe( 'New import wizard: Owner', () => {
	const LAMPS = {
		id: 't8',
		name: 'Lamps',
		owner: 'shop-feed',
		target: { entity: 'post', postType: 'post' },
	};

	function owner() {
		return screen.getByRole( 'textbox', { name: 'Owner' } );
	}

	// Notices also speak through the page's shared live region, so look inside Advanced only.
	const advanced = () =>
		within( screen.getByRole( 'group', { name: 'Advanced' } ) );

	function type( text ) {
		fireEvent.change( owner(), { target: { value: text } } );
	}

	it( 'writes a typed owner to rules.owner, refuses a malformed one and warns of a clash', async () => {
		const calls = answer(
			runRoutes( {
				'GET templates': { items: [ LAMPS ], hasMore: false, total: 1 },
			} )
		);
		open();
		await toMap();
		// Derived from the target while nothing is typed, as EmDash's `deriveOwner` does.
		expect( owner() ).toHaveValue( 'wizard-post' );

		type( 'shop feed' );
		expect( owner() ).toHaveAttribute( 'aria-invalid', 'true' );
		expect(
			screen.getByRole( 'button', { name: 'Next: Preview' } )
		).toBeDisabled();

		type( 'shop-feed' );
		expect(
			await advanced().findByText(
				'The template Lamps has the same owner and imports into the same place: the two imports behave as one, and each one’s missing entries can include the other’s.'
			)
		).toBeInTheDocument();

		// Another post type is no clash.
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Import as' } ),
			{ target: { value: 'post:page' } }
		);
		expect( advanced().queryByText( /has the same owner/ ) ).toBeNull();
		fireEvent.change(
			screen.getByRole( 'combobox', { name: 'Import as' } ),
			{ target: { value: 'post:post' } }
		);

		type( 'my-feed' );
		expect( advanced().queryByText( /has the same owner/ ) ).toBeNull();
		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		const create = calls.find( ( c ) => 'POST jobs' === c.key );
		expect( create.data.template.rules.owner ).toBe( 'my-feed' );
	} );

	it( 'keeps a typed owner when the template is saved as new', async () => {
		const calls = answer(
			runRoutes( {
				'POST templates': ( { data } ) =>
					Promise.resolve( {
						template: {
							id: 't9',
							name: data.name,
							revision: 1,
							template: data.template,
						},
					} ),
			} )
		);
		open();
		await toMap();
		fireEvent.click(
			screen.getByRole( 'checkbox', { name: 'Save as template' } )
		);
		fireEvent.change(
			screen.getByRole( 'textbox', { name: 'Template name' } ),
			{ target: { value: 'Shop lamps' } }
		);
		expect( owner() ).toHaveValue( 'shop-lamps' );
		type( 'lamps-2026' );
		next( 'Next: Preview' );
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		const saved = calls.find( ( c ) => 'POST templates' === c.key );
		expect( saved.data.template.rules.owner ).toBe( 'lamps-2026' );
	} );

	it( 'warns that a saved template under a new owner leaves its entries with the old one', async () => {
		const saved = {
			id: 't3',
			name: 'Products',
			revision: 4,
			needsRemap: false,
			remap: null,
			template: {
				version: 1,
				source: { format: 'csv' },
				target: { entity: 'post', postType: 'post' },
				key: { from: 'sku' },
				fields: { post_title: { type: 'text', from: 'name' } },
				rules: { owner: 'products' },
			},
		};
		const asked = [];
		answer(
			runRoutes( {
				'GET templates': {
					items: [
						{ ...LAMPS, owner: 'lamps' },
						{
							id: 't3',
							name: 'Products',
							owner: 'products',
							target: saved.template.target,
						},
					],
					hasMore: false,
					total: 2,
				},
				'GET templates/t3': saved,
				'GET owners/entries?*': ( request ) => {
					const query = new URLSearchParams(
						request.path.split( '?' )[ 1 ]
					);
					asked.push( Object.fromEntries( query ) );
					return Promise.resolve( {
						owner: query.get( 'owner' ),
						owned: true,
					} );
				},
			} )
		);
		open( '?page=flux-importer&view=new&template=t3' );
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		const picker = await screen.findByRole( 'combobox', {
			name: 'Saved template',
		} );
		await waitFor( () => expect( picker ).toHaveValue( 't3' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Load template' } )
		);
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Back to Map' } )
		);
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		expect( owner() ).toHaveValue( 'products' );
		// Its own owner is no clash.
		expect( advanced().queryByText( /has the same owner/ ) ).toBeNull();

		type( 'products-2' );
		fireEvent.click(
			screen.getByRole( 'radio', {
				name: 'Save the changes to Products',
			} )
		);
		expect(
			await advanced().findByText(
				'The entries earlier imports of Products created keep the owner products. Under a new owner this template no longer treats them as its own, so its missing entries leave them alone.'
			)
		).toBeInTheDocument();
		expect(
			await advanced().findByText(
				'Owner products-2 already owns entries here: this template will treat them as its own (and with Missing from the feed set, may trash or unpublish the ones its feed lacks).'
			)
		).toBeInTheDocument();
		expect( asked ).toEqual(
			expect.arrayContaining( [
				{ owner: 'products', entity: 'post', postType: 'post' },
				{ owner: 'products-2', entity: 'post', postType: 'post' },
			] )
		);

		// Back to its own owner, nothing is left behind.
		type( 'products' );
		await waitFor( () =>
			expect(
				advanced().queryByText( /keep the owner products/ )
			).toBeNull()
		);
	} );

	it( 'leaves a saved template without an owner without one until one is typed', async () => {
		const saved = {
			id: 't4',
			name: 'Ownerless',
			revision: 1,
			needsRemap: false,
			remap: null,
			template: {
				version: 1,
				source: { format: 'csv' },
				target: { entity: 'post', postType: 'post' },
				key: { from: 'sku' },
				fields: { post_title: { type: 'text', from: 'name' } },
			},
		};
		answer(
			runRoutes( {
				'GET templates': {
					items: [ { id: 't4', name: 'Ownerless', owner: null } ],
					hasMore: false,
					total: 1,
				},
				'GET templates/t4': saved,
			} )
		);
		open( '?page=flux-importer&view=new&template=t4' );
		await upload();
		await screen.findByRole( 'cell', { name: 'sku' } );
		const picker = await screen.findByRole( 'combobox', {
			name: 'Saved template',
		} );
		await waitFor( () => expect( picker ).toHaveValue( 't4' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Load template' } )
		);
		await screen.findByText(
			'Dry run of 2 records. Nothing is written yet.'
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Back to Map' } )
		);
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );
		expect( owner() ).toHaveValue( '' );
		expect(
			screen.getByText(
				'The saved template sets no owner, so this import stamps none. Type one to set it: the import then runs with your changes.'
			)
		).toBeInTheDocument();
		type( 'mine' );
		expect(
			screen.getByText( 'Changes to the template' )
		).toBeInTheDocument();
		// Emptied again, it is no owner, not an invalid one, and the template is as saved.
		type( '' );
		expect( owner() ).not.toHaveAttribute( 'aria-invalid' );
		expect(
			screen.getByText( 'Runs the saved template Ownerless.' )
		).toBeInTheDocument();
	} );
} );
