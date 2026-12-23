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
import { Wizard } from '../../Wizard.jsx';

expect.extend( toHaveNoViolations );

// As in Wizard.test.jsx: jsdom is slow on the `:has()` focus rules, which these tests never read.
const insertRule = window.CSSStyleSheet.prototype.insertRule;
window.CSSStyleSheet.prototype.insertRule = function ( rule, index ) {
	return rule.includes( ':has(' ) ? 0 : insertRule.call( this, rule, index );
};

const NO_ROUTE = { code: 'rest_no_route', data: { status: 404 } };
const NO_PRESETS = {
	code: 'NO_PRESETS',
	message: 'No add-on offers presets on this site',
	data: { status: 404 },
};

const PRESETS = {
	items: [
		{
			id: 'rss',
			label: 'RSS or Atom feed',
			description: 'Blog posts, news and podcasts from a feed.',
			variants: [
				{ id: 'rss2', label: 'RSS 2.0' },
				{ id: 'atom', label: 'Atom 1.0' },
			],
		},
		{
			id: 'google-merchant',
			label: 'Google Merchant feed',
			description: 'Products from a Google Merchant Center feed.',
			variants: [ { id: 'rss2', label: 'RSS 2.0' } ],
		},
	],
};

const SOURCE_BLOCK = { format: 'xml', records: 'rss/channel/item' };

const AUTHOR = {
	type: 'text',
	expr: '($c := `dc:creator`[0]; $c ? $c : author[0])',
};

const APPLIED = {
	preset: { id: 'rss', label: 'RSS or Atom feed' },
	variant: { id: 'rss2', label: 'RSS 2.0' },
	source: SOURCE_BLOCK,
	template: {
		version: 1,
		source: SOURCE_BLOCK,
		target: { entity: 'post', postType: 'post' },
		key: { from: 'guid' },
		slug: { from: 'title' },
		fields: {
			post_title: { type: 'text', from: 'title' },
			post_excerpt: { type: 'text', from: 'description' },
			post_thumbnail: { type: 'image', from: 'image' },
		},
		taxonomies: { category: { from: 'category', create: true } },
		publishedAt: { from: 'pubDate', format: 'rfc2822' },
		rules: { mode: 'upsert' },
	},
	unmatched: [ 'author', 'enclosure' ],
	roles: {
		author: { label: 'Author', mapping: AUTHOR },
		enclosure: {
			label: 'Enclosure',
			mapping: { type: 'file', from: 'enclosure/@url' },
		},
	},
};

// The same preset on a post type with no featured images and no category (§2.4).
const NOTE_APPLIED = {
	...APPLIED,
	template: {
		...APPLIED.template,
		target: { entity: 'post', postType: 'flux_note' },
		fields: {
			post_title: { type: 'text', from: 'title' },
			post_excerpt: { type: 'text', from: 'description' },
		},
		taxonomies: undefined,
	},
	unmatched: [ 'author', 'image', 'enclosure', 'categories' ],
	roles: {
		...APPLIED.roles,
		image: { label: 'Image', mapping: { type: 'image', from: 'image' } },
		categories: {
			label: 'Categories',
			mapping: { from: 'category', create: true },
		},
	},
};

const NOTES = { slug: 'flux_note', label: 'Notes', hierarchical: false };

const FEED_SAMPLE = {
	columns: [
		{ key: 'title', values: [ 'Choosing a desk lamp' ] },
		{ key: 'guid', values: [ 'p-101' ] },
		{ key: 'description', values: [ 'Three things to check.' ] },
		{ key: 'pubDate', values: [ 'Fri, 20 Nov 2026 09:30:00 GMT' ] },
		{ key: 'category', values: [ 'Guides' ] },
	],
	records: [
		{
			title: 'Choosing a desk lamp',
			guid: 'p-101',
			description: 'Three things to check.',
			pubDate: 'Fri, 20 Nov 2026 09:30:00 GMT',
			category: 'Guides',
		},
	],
	more: false,
};

const ROUTES = {
	'GET templates': { items: [], hasMore: false, total: 0 },
	'GET sources': { items: [], hasMore: false, total: 0 },
	'GET credentials': { items: [], hasMore: false, total: 0 },
	'GET destinations/post-types': {
		success: true,
		data: [ { slug: 'post', label: 'Posts', hierarchical: false } ],
	},
	'GET destinations/taxonomies': {
		success: true,
		data: [
			{
				slug: 'category',
				label: 'Categories',
				hierarchical: true,
				post_types: [ 'post' ],
			},
		],
	},
	'POST files': {
		success: true,
		data: { id: 9, name: 'feed.xml', size: 40 },
	},
	'POST sample': FEED_SAMPLE,
	'GET presets': PRESETS,
	'GET presets?sourceKind=upload': PRESETS,
	'POST presets/apply': ( request ) =>
		Promise.resolve(
			request.data.postType
				? APPLIED
				: {
						preset: APPLIED.preset,
						variant: APPLIED.variant,
						source: SOURCE_BLOCK,
				  }
		),
};

/**
 * Answers apiFetch by "METHOD route"; a function gets the request, and an Error-free object with a
 * `code` given as `reject` is thrown. Returns the requests made.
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
		if ( ! ( key in routes ) ) {
			return Promise.reject( NO_ROUTE );
		}
		const value = routes[ key ];
		return 'function' === typeof value
			? value( request )
			: Promise.resolve( value );
	} );
	return calls;
}

function open() {
	window.history.replaceState(
		null,
		'',
		'/wp-admin/admin.php?page=flux-importer&view=new'
	);
	return render( <Wizard /> );
}

async function uploadFeed() {
	const input = await screen.findByLabelText( 'Choose a file' );
	const file = new window.File( [ '<rss><channel/></rss>' ], 'feed.xml', {
		type: 'application/xml',
	} );
	await act( async () => {
		fireEvent.change( input, { target: { files: [ file ] } } );
	} );
}

async function pickPreset( label = 'RSS or Atom feed' ) {
	const group = await screen.findByRole( 'group', {
		name: /Start from a preset/,
	} );
	const picker = within( group ).getByRole( 'combobox', { name: 'Preset' } );
	fireEvent.change( picker, {
		target: {
			value: PRESETS.items.find( ( p ) => p.label === label ).id,
		},
	} );
	await act( async () => {
		fireEvent.click(
			within( group ).getByRole( 'button', { name: 'Use preset' } )
		);
	} );
	return group;
}

async function openMapWithPreset() {
	open();
	await uploadFeed();
	await pickPreset();
	await screen.findByRole( 'cell', { name: 'guid' } );
	await act( async () => {
		fireEvent.click( screen.getByRole( 'button', { name: 'Next: Map' } ) );
	} );
	await screen.findByText( 'Mapping from the preset RSS or Atom feed.' );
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

describe( 'Start from a preset', () => {
	it( 'is not shown without an add-on that offers presets', async () => {
		const calls = answer( {
			...ROUTES,
			'GET presets': () => Promise.reject( NO_PRESETS ),
		} );
		open();
		await screen.findByRole( 'group', { name: /Start from a template/ } );
		await waitFor( () =>
			expect( calls.map( ( c ) => c.key ) ).toContain( 'GET presets' )
		);

		expect(
			screen.queryByRole( 'group', { name: /Start from a preset/ } )
		).not.toBeInTheDocument();
		expect( screen.queryByText( /No add-on/ ) ).not.toBeInTheDocument();
	} );

	it( 'lists the presets, waits for the data, then reads the feed with the variant’s source block', async () => {
		const calls = answer( ROUTES );
		open();
		const group = await screen.findByRole( 'group', {
			name: /Start from a preset/,
		} );
		expect(
			within( group ).getByRole( 'option', { name: 'RSS or Atom feed' } )
		).toBeInTheDocument();
		expect(
			within( group ).getByRole( 'option', {
				name: 'Google Merchant feed',
			} )
		).toBeInTheDocument();
		expect(
			within( group ).getByRole( 'button', { name: 'Use preset' } )
		).toBeDisabled();
		expect(
			within( group ).getByText( 'Choose the data, then use the preset.' )
		).toBeInTheDocument();

		await uploadFeed();
		await pickPreset();

		await waitFor( () =>
			expect(
				calls.filter( ( c ) => 'POST sample' === c.key ).pop()?.data
					.source
			).toEqual( SOURCE_BLOCK )
		);
		expect(
			calls.find( ( c ) => 'POST presets/apply' === c.key ).data
		).toEqual( { preset: 'rss', fileId: 9 } );
		expect(
			await within( group ).findByText(
				'Using RSS or Atom feed, read as RSS 2.0.'
			)
		).toBeInTheDocument();
		expect(
			await screen.findByRole( 'cell', { name: 'guid' } )
		).toBeInTheDocument();
	} );

	it( 'the picker sends the source’s kind', async () => {
		const calls = answer( {
			...ROUTES,
			'GET presets?sourceKind=upload': {
				items: [ PRESETS.items[ 0 ] ],
			},
		} );
		open();
		const group = await screen.findByRole( 'group', {
			name: /Start from a preset/,
		} );
		// Before there is data, every preset is listed.
		expect( calls.map( ( c ) => c.key ) ).toContain( 'GET presets' );
		const picker = within( group ).getByRole( 'combobox', {
			name: 'Preset',
		} );
		fireEvent.change( picker, { target: { value: 'google-merchant' } } );

		await uploadFeed();

		await waitFor( () =>
			expect(
				within( group ).queryByRole( 'option', {
					name: 'Google Merchant feed',
				} )
			).not.toBeInTheDocument()
		);
		expect( calls.map( ( c ) => c.key ) ).toContain(
			'GET presets?sourceKind=upload'
		);
		// A choice the data's kind doesn't offer is no longer chosen.
		expect( picker ).toHaveValue( '' );
		expect(
			within( group ).getByRole( 'button', { name: 'Use preset' } )
		).toBeDisabled();
	} );

	it( 'says why a preset can’t be used, and changes nothing', async () => {
		const calls = answer( {
			...ROUTES,
			'POST presets/apply': () =>
				Promise.reject( {
					code: 'LICENCE_REQUIRED',
					message: 'Activate Flux Importer Pro to use presets.',
					data: { status: 403 },
				} ),
		} );
		open();
		await uploadFeed();
		const group = await pickPreset();

		expect(
			await within( group ).findByText(
				'Activate Flux Importer Pro to use presets.'
			)
		).toBeInTheDocument();
		expect( calls.filter( ( c ) => 'POST sample' === c.key ) ).toHaveLength(
			0
		);
		expect( screen.getByLabelText( 'Records path (XPath)' ) ).toHaveValue(
			''
		);
	} );

	it( 'loads the preset’s template on Map instead of suggestions, and lists the roles left unmatched', async () => {
		const calls = answer( ROUTES );
		const { container } = open();
		await uploadFeed();
		await pickPreset();
		await screen.findByRole( 'cell', { name: 'guid' } );

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Next: Map' } )
			);
		} );
		await screen.findByRole( 'heading', { level: 2, name: 'Map' } );

		expect(
			await screen.findByText(
				'Mapping from the preset RSS or Atom feed.'
			)
		).toBeInTheDocument();
		const applies = calls.filter( ( c ) => 'POST presets/apply' === c.key );
		expect( applies ).toHaveLength( 2 );
		expect( applies[ 1 ].data ).toEqual( {
			preset: 'rss',
			fileId: 9,
			postType: 'post',
		} );
		expect(
			screen.getByRole( 'combobox', { name: 'Value for Title' } )
		).toHaveValue( 'title' );
		expect(
			screen.getByRole( 'combobox', { name: 'Value for Key' } )
		).toHaveValue( 'guid' );
		expect(
			screen.queryByText( /Suggestions by name matching/ )
		).not.toBeInTheDocument();

		const unmatched = screen.getByRole( 'group', {
			name: 'Not mapped by the preset',
		} );
		expect( within( unmatched ).getByText( 'Author' ) ).toBeInTheDocument();
		expect(
			within( unmatched ).getByText( AUTHOR.expr )
		).toBeInTheDocument();
		expect(
			within( unmatched ).getByText( 'enclosure/@url' )
		).toBeInTheDocument();
		let results;
		await act( async () => {
			results = await axe( container );
		} );
		expect( results ).toHaveNoViolations();
	} );

	it( 'falls back to suggestions when Map can’t apply the preset', async () => {
		let applies = 0;
		answer( {
			...ROUTES,
			'POST presets/apply': ( request ) => {
				applies += 1;
				return request.data.postType
					? Promise.reject( {
							code: 'LICENCE_REQUIRED',
							message: 'The licence lapsed.',
							data: { status: 403, refusedBy: 'extension' },
					  } )
					: Promise.resolve( {
							preset: APPLIED.preset,
							variant: APPLIED.variant,
							source: SOURCE_BLOCK,
					  } );
			},
		} );
		open();
		await uploadFeed();
		await pickPreset();
		await screen.findByRole( 'cell', { name: 'guid' } );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Next: Map' } )
			);
		} );

		expect(
			await screen.findByText( /Suggestions by name matching/ )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'This preset is not available on this site. The licence lapsed.'
			)
		).toBeInTheDocument();
		expect( applies ).toBe( 2 );
	} );

	it( 'applies the preset again when the post type changes on Map', async () => {
		const calls = answer( {
			...ROUTES,
			'GET destinations/post-types': {
				success: true,
				data: [
					...ROUTES[ 'GET destinations/post-types' ].data,
					NOTES,
				],
			},
			'POST presets/apply': ( request ) =>
				Promise.resolve(
					'flux_note' === request.data.postType
						? NOTE_APPLIED
						: ROUTES[ 'POST presets/apply' ]( request )
				),
		} );
		await openMapWithPreset();
		expect(
			screen.getByRole( 'combobox', { name: 'Value for Featured image' } )
		).toHaveValue( 'image' );

		await act( async () => {
			fireEvent.change(
				screen.getByRole( 'combobox', { name: 'Import as' } ),
				{ target: { value: 'post:flux_note' } }
			);
		} );

		const unmatched = await screen.findByRole( 'group', {
			name: 'Not mapped by the preset',
		} );
		expect(
			await within( unmatched ).findByText( 'Categories' )
		).toBeInTheDocument();
		expect( within( unmatched ).getByText( 'Image' ) ).toBeInTheDocument();
		const applies = calls.filter( ( c ) => 'POST presets/apply' === c.key );
		expect( applies ).toHaveLength( 3 );
		expect( applies[ 2 ].data ).toEqual( {
			preset: 'rss',
			fileId: 9,
			postType: 'flux_note',
		} );
		expect(
			screen.getByRole( 'combobox', { name: 'Import as' } )
		).toHaveValue( 'post:flux_note' );
		// No featured image is left mapped, so the draft can't fail thumbnail_not_supported.
		expect(
			screen.getByRole( 'combobox', { name: 'Value for Featured image' } )
		).toHaveValue( '' );
		expect(
			screen.getByRole( 'combobox', { name: 'Value for Title' } )
		).toHaveValue( 'title' );
		expect(
			screen.getByText( 'Mapping from the preset RSS or Atom feed.' )
		).toBeInTheDocument();
		expect(
			screen.queryByText( /Suggestions by name matching/ )
		).not.toBeInTheDocument();
	} );

	it( 'drops an answer for the post type the admin has since left', async () => {
		let late;
		const calls = answer( {
			...ROUTES,
			'GET destinations/post-types': {
				success: true,
				data: [
					...ROUTES[ 'GET destinations/post-types' ].data,
					NOTES,
				],
			},
			'POST presets/apply': ( request ) => {
				if ( 'post' === request.data.postType ) {
					return new Promise( ( resolve ) => {
						late = () => resolve( APPLIED );
					} );
				}
				return Promise.resolve(
					'flux_note' === request.data.postType
						? NOTE_APPLIED
						: ROUTES[ 'POST presets/apply' ]( request )
				);
			},
		} );
		open();
		await uploadFeed();
		await pickPreset();
		await screen.findByRole( 'cell', { name: 'guid' } );
		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Next: Map' } )
			);
		} );
		await waitFor( () => expect( late ).toBeDefined() );

		await act( async () => {
			fireEvent.change(
				await screen.findByRole( 'combobox', { name: 'Import as' } ),
				{ target: { value: 'post:flux_note' } }
			);
		} );
		await screen.findByText( 'Mapping from the preset RSS or Atom feed.' );
		await act( async () => late() );

		expect(
			screen.getByRole( 'combobox', { name: 'Import as' } )
		).toHaveValue( 'post:flux_note' );
		expect(
			screen.getByRole( 'combobox', { name: 'Value for Featured image' } )
		).toHaveValue( '' );
		expect(
			within(
				screen.getByRole( 'group', {
					name: 'Not mapped by the preset',
				} )
			).getByText( 'Categories' )
		).toBeInTheDocument();
		expect(
			calls.filter( ( c ) => 'POST presets/apply' === c.key )
		).toHaveLength( 3 );
	} );

	it( 'applies the preset again for the post type Detect with AI answers', async () => {
		window.fluxImporterImports.aiConfigured = true;
		const calls = answer( {
			...ROUTES,
			'GET destinations/post-types': {
				success: true,
				data: [
					...ROUTES[ 'GET destinations/post-types' ].data,
					NOTES,
				],
			},
			'POST ai/detect-setup': {
				success: true,
				data: {
					entity_type: 'post',
					post_type: 'flux_note',
					unique_fields: [ 'title' ],
				},
			},
			'POST presets/apply': ( request ) =>
				Promise.resolve(
					'flux_note' === request.data.postType
						? NOTE_APPLIED
						: ROUTES[ 'POST presets/apply' ]( request )
				),
		} );
		await openMapWithPreset();

		await act( async () => {
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Detect with AI' } )
			);
		} );

		const unmatched = await screen.findByRole( 'group', {
			name: 'Not mapped by the preset',
		} );
		expect(
			await within( unmatched ).findByText( 'Categories' )
		).toBeInTheDocument();
		const applies = calls.filter( ( c ) => 'POST presets/apply' === c.key );
		expect( applies ).toHaveLength( 3 );
		expect( applies[ 2 ].data.postType ).toBe( 'flux_note' );
		expect(
			screen.getByRole( 'combobox', { name: 'Import as' } )
		).toHaveValue( 'post:flux_note' );
		// The preset's rows are back, its key included, not the detected unique field.
		expect(
			screen.getByRole( 'combobox', { name: 'Value for Key' } )
		).toHaveValue( 'guid' );
		expect(
			screen.getByRole( 'combobox', { name: 'Value for Title' } )
		).toHaveValue( 'title' );
		expect(
			screen.getByRole( 'combobox', { name: 'Value for Excerpt' } )
		).toHaveValue( 'description' );
		expect(
			screen.getByText( 'Mapping from the preset RSS or Atom feed.' )
		).toBeInTheDocument();
	} );
} );
