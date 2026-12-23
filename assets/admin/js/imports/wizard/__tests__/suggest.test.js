import { aiNotes, aiRequest, byName, fromAi } from '../map/suggest.js';
import { lookupNote, namesFor, suggestable } from '../fields.js';

const posts = {
	version: 1,
	target: { entity: 'post', postType: 'page' },
	fields: {},
};
const users = { version: 1, target: { entity: 'user' }, fields: {} };
const terms = {
	version: 1,
	target: { entity: 'term', taxonomy: 'category' },
	fields: {},
};
const rows = ( matches ) => matches.map( ( [ row ] ) => row );

describe( 'lookup fields are never suggested (Ruling 58)', () => {
	it( 'leaves Author and Parent of a post to the user', () => {
		const out = byName(
			posts,
			[ 'sku', 'title', 'author', 'post_author', 'parent', 'postparent' ],
			[]
		);

		expect( rows( out ) ).toEqual( [ 'key', 'field:post_title' ] );
	} );

	it( 'leaves Role of a user to the user', () => {
		const out = byName( users, [ 'login', 'email', 'role', 'roles' ], [] );

		expect( rows( out ) ).toEqual( [
			'field:user_login',
			'field:user_email',
		] );
	} );

	it( 'still suggests a term parent, which slug or name finds', () => {
		const out = byName( terms, [ 'id', 'name', 'parent' ], [] );

		expect( rows( out ) ).toEqual( [
			'key',
			'field:name',
			'field:parent',
		] );
	} );

	it( 'drops an AI answer for them too', () => {
		const answer = {
			method: 'ai',
			fields: [
				{ field: 'post_author', from: 'author' },
				{ field: 'post_excerpt', from: 'summary' },
			],
			template: {
				key: { from: 'sku' },
				fields: {
					post_author: { type: 'text', from: 'author' },
					post_excerpt: { type: 'text', from: 'summary' },
				},
			},
		};

		expect(
			rows( fromAi( answer, posts, {}, [ 'sku', 'summary' ], [] ) )
		).toEqual( [ 'key', 'field:post_excerpt' ] );
	} );

	it( 'names them in a note', () => {
		expect( namesFor( 'field:post_author' ) ).toEqual( [] );
		expect( suggestable( 'post', 'post_parent' ) ).toBe( false );
		expect( suggestable( 'term', 'parent' ) ).toBe( true );
		expect( lookupNote( 'post' ) ).toBe(
			'Author and Parent look up existing users and posts, so they aren’t suggested.'
		);
		expect( lookupNote( 'user' ) ).toBe(
			'Role looks up an existing role, so it isn’t suggested.'
		);
		expect( lookupNote( 'term' ) ).toBeNull();
	} );
} );

describe( 'a provider’s referenceMatch (connectors.md §2.8)', () => {
	// Airtable's linked records: `_id` keys, a link names the linked record's `_id`.
	const hints = { key: '_id', referenceMatch: 'key' };
	const airtable = { ...posts, source: { format: 'jsonl' } };

	it( 'suggests a post’s Parent by name as a reference with the hinted match', () => {
		const out = byName(
			airtable,
			[ '_id', 'Name', 'Parent', 'Author' ],
			[],
			hints
		);

		expect( out ).toContainEqual( [
			'field:post_parent',
			{ type: 'reference', from: 'Parent', match: 'key' },
			'name',
			true,
		] );
		// Author looks up a user, which a reference can't name: still left to the user.
		expect( rows( out ) ).toEqual( [
			'key',
			'field:post_title',
			'field:post_parent',
		] );
		for ( const match of [ 'id', 'slug' ] ) {
			expect(
				byName( airtable, [ 'post_parent' ], [], {
					referenceMatch: match,
				} )
			).toEqual( [
				[
					'field:post_parent',
					{ type: 'reference', from: 'post_parent', match },
					'name',
					true,
				],
			] );
		}
	} );

	it( 'reads a dotted key, which the sample names in backticks, with an expression', () => {
		expect( byName( airtable, [ '`Post.Parent`' ], [], hints ) ).toEqual( [
			[
				'field:post_parent',
				{ type: 'reference', expr: '`Post.Parent`', match: 'key' },
				'name',
				true,
			],
		] );
	} );

	it( 'suggests no reference without the hint, or with one that isn’t a match', () => {
		for ( const without of [
			{},
			{ key: '_id' },
			{ referenceMatch: 'name' },
			{ referenceMatch: [ 'key' ] },
		] ) {
			expect(
				rows( byName( airtable, [ '_id', 'Parent' ], [], without ) )
			).not.toContain( 'field:post_parent' );
		}
	} );

	it( 'leaves a user’s Role out, and a term’s Parent as it was', () => {
		expect(
			rows( byName( users, [ 'login', 'email', 'role' ], [], hints ) )
		).toEqual( [ 'field:user_login', 'field:user_email' ] );
		expect(
			byName( terms, [ 'parent' ], [], hints ).find(
				( [ row ] ) => 'field:parent' === row
			)[ 1 ]
		).toEqual( { type: 'text', from: 'parent' } );
	} );

	it( 'keeps a Parent the draft already maps', () => {
		const draft = {
			...airtable,
			fields: { post_parent: { type: 'number', from: 'parent_id' } },
		};

		expect(
			rows( byName( draft, [ 'Parent', 'parent_id' ], [], hints ) )
		).toEqual( [] );
	} );

	it( 'sends the hinted match and the Parent as kept, and refills it after the AI', () => {
		const sample = {
			columns: [ '_id', 'Parent', 'Summary' ].map( ( key ) => ( {
				key,
			} ) ),
			records: [ { _id: 'rec1', Parent: [ 'rec0' ], Summary: 'S' } ],
		};
		const named = byName(
			airtable,
			[ '_id', 'Parent', 'Summary' ],
			[],
			hints
		);
		const body = aiRequest(
			airtable,
			named,
			[ 'key', 'field:post_parent' ],
			sample,
			'jsonl',
			hints
		);

		expect( body.reference_match ).toBe( 'key' );
		expect( body.template.fields.post_parent ).toEqual( {
			type: 'reference',
			from: 'Parent',
			match: 'key',
		} );
		expect(
			aiRequest( airtable, [], [], sample, 'jsonl', { key: '_id' } )
		).not.toHaveProperty( 'reference_match' );
		expect(
			aiRequest( airtable, [], [], sample, 'jsonl', {
				referenceMatch: 'name',
			} )
		).not.toHaveProperty( 'reference_match' );

		const answer = {
			method: 'ai',
			fields: [ { field: 'post_excerpt', from: 'Summary' } ],
			template: {
				fields: { post_excerpt: { type: 'text', from: 'Summary' } },
			},
		};
		expect(
			fromAi(
				answer,
				airtable,
				{},
				[ '_id', 'Parent', 'Summary' ],
				[],
				hints
			)
		).toContainEqual( [
			'field:post_parent',
			{ type: 'reference', from: 'Parent', match: 'key' },
			'name',
		] );
	} );

	it( 'says only Author isn’t suggested', () => {
		expect( lookupNote( 'post', hints ) ).toBe(
			'Author looks up existing users, so it isn’t suggested.'
		);
		expect( lookupNote( 'post', { referenceMatch: 'name' } ) ).toBe(
			'Author and Parent look up existing users and posts, so they aren’t suggested.'
		);
		expect( lookupNote( 'user', hints ) ).toBe(
			'Role looks up an existing role, so it isn’t suggested.'
		);
		expect( lookupNote( 'term', hints ) ).toBeNull();
		expect( namesFor( 'field:post_parent' ) ).toEqual( [] );
		expect( namesFor( 'field:post_parent', null, hints ) ).toEqual( [
			'postparent',
			'parent',
		] );
		// The AI is never asked about a reference, so its answer for one is still dropped.
		expect( suggestable( 'post', 'post_parent' ) ).toBe( false );
	} );
} );

describe( 'AI suggestions (parity slice 13)', () => {
	const sample = {
		columns: [ 'sku', 'title', 'name', 'body', 'cost' ].map( ( key ) => ( {
			key,
		} ) ),
		records: [ { sku: 'a', title: 'A', name: 'N', body: 'B', cost: '1' } ],
	};

	it( 'settles a field matched by its own name or label', () => {
		const out = byName( posts, [ 'sku', 'title', 'body' ], [] );

		expect(
			out.map( ( [ row, , , settled ] ) => [ row, settled ] )
		).toEqual( [
			[ 'key', false ],
			[ 'field:post_title', true ],
			[ 'field:post_content', false ],
		] );
	} );

	it( 'sends the kept mappings, the settled fields, the key column and the sample', () => {
		const base = {
			...posts,
			fields: { 'meta:price': { type: 'number', from: 'cost' } },
		};
		const named = byName( base, [ 'sku', 'title', 'body' ], [] );

		const body = aiRequest(
			base,
			named,
			[
				'key',
				'field:post_title',
				'field:meta:price',
				'field:meta:colour',
			],
			sample,
			'csv'
		);

		expect( body ).toEqual( {
			target: { entity: 'post', postType: 'page' },
			template: {
				fields: {
					'meta:price': { type: 'number', from: 'cost' },
					post_title: { type: 'text', from: 'title' },
				},
				taxonomies: {},
			},
			custom: [ 'meta:colour' ],
			key_column: 'sku',
			sample: {
				format: 'csv',
				keys: [ 'sku', 'title', 'name', 'body', 'cost' ],
				records: sample.records,
			},
		} );
	} );

	it( 'merges the answer over name matching as EmDash does', () => {
		const template = {
			...posts,
			key: { from: 'sku' },
			fields: {
				post_title: { type: 'text', from: 'name' },
				post_content: { type: 'text', from: 'body' },
				post_excerpt: { type: 'text', from: 'title' },
			},
		};
		const meta = {
			key: { origin: 'name' },
			'field:post_title': { origin: 'name' },
			'field:post_content': { origin: 'name' },
			'field:post_excerpt': { origin: 'user' },
		};
		const answer = {
			method: 'ai',
			fields: [
				{ field: 'post_status', from: 'name' },
				{ field: 'post_content', from: null },
			],
			template: {
				fields: { post_status: { type: 'text', from: 'name' } },
			},
		};

		const out = fromAi(
			answer,
			template,
			meta,
			[ 'sku', 'name', 'body', 'title' ],
			[]
		);

		expect( out ).toEqual( [
			[ 'field:post_status', { type: 'text', from: 'name' }, 'ai' ],
			// The AI's empty answer is final for its field.
			[ 'field:post_content', null, 'ai' ],
			// Name matching's Title used the key the AI took: it drops, then nothing else fits it.
			[ 'field:post_title', null, 'ai' ],
		] );
	} );

	it( 'proposes the hinted key when the sample has it', () => {
		const hints = { key: '_id', referenceMatch: 'key' };
		const out = byName( posts, [ 'id', '_id', 'title' ], [], hints );

		expect( out[ 0 ] ).toEqual( [ 'key', { from: '_id' }, 'name', true ] );
		// A settled key is sent as kept, so the AI doesn't propose another.
		const body = aiRequest( posts, out, [ 'key' ], sample, 'jsonl' );
		expect( body.template.key ).toEqual( { from: '_id' } );
		expect( body.key_column ).toBe( '_id' );

		// Without it in the sample, name matching proposes the key as before.
		expect( byName( posts, [ 'id', 'title' ], [], hints )[ 0 ] ).toEqual( [
			'key',
			{ from: 'id' },
			'name',
			false,
		] );
		// A key the draft already has stays.
		expect(
			rows(
				byName(
					{ ...posts, key: { from: 'sku' } },
					[ '_id', 'sku' ],
					[],
					hints
				)
			)
		).toEqual( [] );
	} );

	it( 'maps an html key to the content as HTML with its images imported', () => {
		// Notion's page content (`suggest.html`, connectors.md §2.8).
		const notion = { ...posts, source: { format: 'jsonl' } };
		const hints = {
			key: '_id',
			referenceMatch: 'key',
			html: [ '_content' ],
		};
		const out = byName(
			notion,
			[ '_id', 'Name', '_content', 'body' ],
			[],
			hints
		);

		expect( out ).toContainEqual( [
			'field:post_content',
			{
				type: 'portableText',
				from: '_content',
				format: 'html',
				images: 'import',
				imageErrors: 'drop',
			},
			'name',
			true,
		] );

		// Another key matched to the content gets no HTML options.
		expect(
			byName( notion, [ '_id', 'body' ], [], hints ).find(
				( [ row ] ) => 'field:post_content' === row
			)
		).toEqual( [
			'field:post_content',
			{ type: 'text', from: 'body' },
			'name',
			false,
		] );
		// Nor does an html key matched to a field that isn't Portable Text.
		const titled = byName( notion, [ 'title' ], [], { html: [ 'title' ] } );
		expect( titled ).toEqual( [
			[
				'field:post_title',
				{ type: 'text', from: 'title' },
				'name',
				true,
			],
		] );
	} );

	it( 'sends the html keys with the AI request', () => {
		const hints = { html: [ '_content' ] };
		const body = aiRequest( posts, [], [], sample, 'jsonl', hints );
		expect( body.html ).toEqual( [ '_content' ] );
		expect(
			aiRequest( posts, [], [], sample, 'jsonl' ).html
		).toBeUndefined();
	} );

	// An API connector's records: JSON Lines, where the sample quotes a key holding a dot.
	const records = { ...posts, source: { format: 'jsonl' } };

	it( 'maps a dotted key, which the sample names in backticks, with an expression', () => {
		const out = byName( records, [ '`Record.id`', '`Post.Title`' ], [], {
			key: '`Record.id`',
		} );

		expect( out ).toEqual( [
			[ 'key', { expr: '`Record.id`' }, 'name', true ],
			[
				'field:post_title',
				{ type: 'text', expr: '`Post.Title`' },
				'name',
				// Its own name, so it is settled as a `from` would be.
				true,
			],
		] );
		// An expression the draft maps holds its key, as `from` does.
		expect(
			rows(
				byName(
					{
						...records,
						fields: {
							post_excerpt: {
								type: 'text',
								expr: '`Post.Title`',
							},
						},
					},
					[ '`Post.Title`' ],
					[]
				)
			)
		).toEqual( [] );
	} );

	it( 'applies an AI answer that maps a dotted key with an expression', () => {
		const answer = {
			method: 'ai',
			fields: [ { field: 'menu_order', from: '`No. of units`' } ],
			template: {
				key: { expr: '`Record.id`' },
				fields: {
					menu_order: { type: 'number', expr: '`No. of units`' },
				},
			},
		};
		const template = {
			...records,
			fields: { post_title: { type: 'text', expr: '`No. of units`' } },
		};

		const out = fromAi(
			answer,
			template,
			{ 'field:post_title': { origin: 'name' } },
			[ '`Record.id`', '`No. of units`' ],
			[]
		);

		expect( out ).toEqual( [
			[ 'key', { expr: '`Record.id`' }, 'ai' ],
			[
				'field:menu_order',
				{ type: 'number', expr: '`No. of units`' },
				'ai',
			],
			// Name matching's Title read the key the AI took: it drops.
			[ 'field:post_title', null, 'ai' ],
		] );
	} );

	it( 'maps a CSV header with a backtick with from, as a column name', () => {
		const csv = { ...posts, source: { format: 'csv' } };

		expect( byName( csv, [ 'Customer`s id', '`Title`' ], [] ) ).toEqual( [
			[
				'field:post_title',
				{ type: 'text', from: '`Title`' },
				'name',
				true,
			],
		] );
		const answer = {
			method: 'ai',
			fields: [ { field: 'post_excerpt', from: '`Title`' } ],
			template: {
				key: { from: 'Customer`s id' },
				fields: { post_excerpt: { type: 'text', from: '`Title`' } },
			},
		};
		expect(
			fromAi( answer, csv, {}, [ 'Customer`s id', '`Title`' ], [] )
		).toEqual( [
			[ 'key', { from: 'Customer`s id' }, 'ai' ],
			[ 'field:post_excerpt', { type: 'text', from: '`Title`' }, 'ai' ],
		] );
		// A hand-written expression with a backtick holds no key.
		expect(
			byName(
				{
					...records,
					fields: {
						post_excerpt: {
							type: 'text',
							expr: '$string(`Post.Title`)',
						},
					},
				},
				[ '`Post.Title`' ],
				[]
			)[ 0 ][ 1 ]
		).toEqual( { type: 'text', expr: '`Post.Title`' } );
	} );

	it( 'says each AI warning in plain words, never the provider’s', () => {
		expect(
			aiNotes( [
				{ code: 'ai_auth_failed' },
				{ code: 'ai_unknown_field', count: 2 },
				{ code: 'ai_option_dropped', count: 1 },
				{ code: 'reference_not_suggested', fields: [ 'post_author' ] },
			] )
		).toEqual( [
			'The AI provider refused the key, so only name matching was used.',
			'2 AI suggestions named fields that do not exist and were dropped.',
			'1 option the AI suggested is not allowed and was dropped.',
		] );
	} );
} );
