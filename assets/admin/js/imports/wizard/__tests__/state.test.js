import { ownerClash, sameTarget } from '../map/Owner.jsx';
import {
	draftOf,
	initialState,
	keyOf,
	mapBlocker,
	mappingFor,
	mappingNames,
	presetPending,
	reducer,
} from '../state.js';

const TEMPLATE = {
	version: 1,
	source: { format: 'csv' },
	target: { entity: 'post', postType: 'post' },
	key: { from: 'sku' },
	slug: { from: 'name' },
	fields: {
		post_title: { type: 'text', from: 'name' },
		'meta:price': { type: 'number', from: 'price' },
	},
	taxonomies: { category: { from: 'cats', create: true } },
};

describe( 'rules.updateFields', () => {
	it( 'names each field, the slug and each taxonomy as the format does', () => {
		expect( mappingNames( TEMPLATE ) ).toEqual( [
			'post_title',
			'meta:price',
			'slug',
			'taxonomies.category',
		] );
	} );

	it( 'keeps only the names the draft still maps, once each, in their order', () => {
		const state = {
			...initialState,
			template: {
				...TEMPLATE,
				rules: {
					owner: 'shop',
					updateFields: [
						'taxonomies.category',
						'meta:gone',
						'meta:price',
						'meta:price',
					],
				},
			},
		};
		expect( draftOf( state ).rules ).toEqual( {
			owner: 'shop',
			updateFields: [ 'taxonomies.category', 'meta:price' ],
		} );
		// The draft itself is left as it is.
		expect( state.template.rules.updateFields ).toHaveLength( 4 );
	} );

	it( 'drops the key when none of its names is mapped any more', () => {
		const state = {
			...initialState,
			template: {
				...TEMPLATE,
				rules: { owner: 'shop', updateFields: [ 'meta:gone' ] },
			},
		};
		expect( draftOf( state ).rules ).toEqual( { owner: 'shop' } );
	} );
} );

describe( 'rules.owner', () => {
	const POSTS = { entity: 'post', postType: 'post' };
	const TEMPLATES = [
		{ id: 'a', name: 'Lamps', owner: 'shop', target: POSTS },
		{
			id: 'b',
			name: 'Pages',
			owner: 'shop',
			target: { entity: 'post', postType: 'page' },
		},
		{
			id: 'c',
			name: 'Cats',
			owner: 'shop',
			target: { entity: 'term', taxonomy: 'category' },
		},
	];

	it( 'clashes only with another template of the same owner and target', () => {
		expect( ownerClash( 'shop', POSTS, TEMPLATES, null )?.name ).toBe(
			'Lamps'
		);
		expect( ownerClash( 'shop', POSTS, TEMPLATES, 'a' ) ).toBeNull();
		expect( ownerClash( 'other', POSTS, TEMPLATES, null ) ).toBeNull();
		expect(
			ownerClash(
				'shop',
				{ entity: 'term', taxonomy: 'category' },
				TEMPLATES,
				null
			)?.name
		).toBe( 'Cats' );
		expect( sameTarget( { entity: 'user' }, { entity: 'user' } ) ).toBe(
			true
		);
		expect( sameTarget( undefined, POSTS ) ).toBe( false );
	} );

	it( 'writes a valid typed owner, keeps the last valid one while a bad one is typed, and blocks Next', () => {
		let state = { ...initialState, template: { ...TEMPLATE } };
		state = reducer( state, { type: 'ownerTyped', text: 'shop-2' } );
		expect( state.template.rules ).toEqual( { owner: 'shop-2' } );
		state = reducer( state, { type: 'ownerTyped', text: 'shop 2' } );
		expect( state.template.rules ).toEqual( { owner: 'shop-2' } );
		expect( mapBlocker( state ) ).toBe(
			'Use 1 to 100 letters, digits, dots, underscores, colons or hyphens for the owner'
		);
	} );

	it( 'a typed owner wins over the one derived from a new name', () => {
		const base = {
			id: 't',
			name: 'Old',
			template: { ...TEMPLATE, rules: { owner: 'old' } },
		};
		let state = { ...initialState, base, template: base.template };
		state = reducer( state, {
			type: 'saveChanged',
			save: { kind: 'new', name: 'Copy' },
		} );
		expect( draftOf( state ).rules.owner ).toBe( 'copy' );
		state = reducer( state, { type: 'ownerTyped', text: 'mine' } );
		expect( draftOf( state ).rules.owner ).toBe( 'mine' );
	} );

	it( 'null takes the owner away again and drops an empty rules', () => {
		let state = { ...initialState, template: { ...TEMPLATE } };
		state = reducer( state, { type: 'ownerTyped', text: 'x' } );
		state = reducer( state, { type: 'ownerTyped', text: null } );
		expect( state.template ).not.toHaveProperty( 'rules' );
		expect( state.ownerTyped ).toBe( false );
	} );
} );

describe( 'the Published date', () => {
	const at = { from: 'date_gmt', format: 'yyyy-MM-dd HH:mm:ss', tz: 'UTC' };

	it( 'saves the row as the top-level publishedAt and loads it back, keeping tz UTC', () => {
		let state = { ...initialState, save: { kind: 'none', name: '' } };
		state = reducer( state, {
			type: 'rowSet',
			row: 'publishedAt',
			mapping: at,
		} );
		const saved = draftOf( state );
		expect( saved.publishedAt ).toEqual( at );
		expect( saved.fields ).toEqual( {} );

		const loaded = reducer( initialState, {
			type: 'templateLoaded',
			base: {
				id: 't1',
				name: 'Dated',
				revision: 1,
				template: { ...TEMPLATE, publishedAt: at },
				needsRemap: false,
			},
		} );
		expect( loaded.template.publishedAt ).toEqual( at );
		expect( loaded.meta.publishedAt ).toEqual( { origin: 'template' } );
		expect( draftOf( loaded ).publishedAt.tz ).toBe( 'UTC' );
	} );

	it( 'is a mapping name rules.updateFields can list', () => {
		expect( mappingNames( { ...TEMPLATE, publishedAt: at } ) ).toEqual( [
			'post_title',
			'meta:price',
			'slug',
			'publishedAt',
			'taxonomies.category',
		] );
	} );

	it( 'keeps its settings when another key is chosen, and is dropped for a user or term', () => {
		let state = {
			...initialState,
			template: { ...TEMPLATE, publishedAt: at },
		};
		state = reducer( state, {
			type: 'rowSet',
			row: 'publishedAt',
			mapping: { ...at, from: 'pubDate' },
		} );
		expect( state.template.publishedAt ).toEqual( {
			...at,
			from: 'pubDate',
		} );
		const user = reducer( state, {
			type: 'targetChanged',
			target: { entity: 'user' },
		} );
		expect( user.template.publishedAt ).toBeUndefined();
	} );

	it( 'blocks Next with Date mapped too, and not with a schedule', () => {
		const base = {
			...initialState,
			save: { kind: 'none', name: '' },
			suggestion: { status: 'done', by: '' },
		};
		const both = {
			...base,
			template: {
				...TEMPLATE,
				publishedAt: at,
				fields: {
					...TEMPLATE.fields,
					post_date: { type: 'date', from: 'date' },
				},
			},
		};
		expect( mapBlocker( both ) ).toBe(
			'Published date and Date both write the post’s date: map only one of them'
		);
		const scheduled = {
			...base,
			template: {
				...TEMPLATE,
				publishedAt: at,
				publishAt: { from: 'go' },
			},
		};
		expect( mapBlocker( scheduled ) ).toBeNull();
	} );
} );

describe( 'keys a mapping reads', () => {
	const json = { ...TEMPLATE, source: { format: 'jsonl' } };

	it( 'reads a backtick key with expr in JSON, and a CSV or XLSX header with from', () => {
		expect( mappingFor( json, 'key', '`a.b`' ) ).toEqual( {
			expr: '`a.b`',
		} );
		for ( const format of [ 'csv', 'xlsx', 'xml' ] ) {
			const t = { ...TEMPLATE, source: { format } };
			expect( mappingFor( t, 'key', 'Customer`s id' ) ).toEqual( {
				from: 'Customer`s id',
			} );
			expect( mappingFor( t, 'field:post_title', '`Title`.v1' ) ).toEqual(
				{ type: 'text', from: '`Title`.v1' }
			);
		}
	} );

	it( 'takes an expr for a key only when it is one of a JSON sample’s keys', () => {
		const keys = [ '`a.b`', 'Customer`s id' ];
		expect( keyOf( { from: 'Customer`s id' }, keys, 'csv' ) ).toBe(
			'Customer`s id'
		);
		expect( keyOf( { expr: '`a.b`' }, keys, 'jsonl' ) ).toBe( '`a.b`' );
		expect( keyOf( { expr: '$string(`a.b`)' }, keys, 'json' ) ).toBe(
			undefined
		);
		expect( keyOf( { expr: '`a.b`' }, keys, 'csv' ) ).toBe( undefined );
	} );
} );

describe( 'a preset', () => {
	const chosen = ( state ) =>
		reducer( state, {
			type: 'presetChosen',
			preset: { id: 'rss', label: 'RSS or Atom feed' },
			variant: { id: 'rss2', label: 'RSS 2.0' },
			sourceBlock: { format: 'xml', records: 'rss/channel/item' },
		} );

	it( 'starts the draft afresh, read with its variant’s source block, and waits for Map', () => {
		const loaded = {
			...initialState,
			source: { kind: 'upload', id: 9, label: 'feed.xml' },
			base: { id: 't1', name: 'Old', template: TEMPLATE },
			template: TEMPLATE,
			meta: { key: { origin: 'template' } },
		};

		const state = chosen( loaded );

		expect( state.template ).toEqual( {
			version: 1,
			source: { format: 'xml', records: 'rss/channel/item' },
			target: { entity: 'post', postType: 'post' },
			fields: {},
		} );
		expect( state.base ).toBeNull();
		expect( state.meta ).toEqual( {} );
		expect( state.sample ).toBeNull();
		expect( state.sampleAsk ).toBe( loaded.sampleAsk + 1 );
		expect( presetPending( state ) ).toBe( true );
		expect(
			presetPending( {
				...state,
				template: { ...state.template, target: { entity: 'user' } },
			} )
		).toBe( false );
	} );

	it( 'is applied once, keeping the data as Source reads it, and a refusal leaves Map to suggestions', () => {
		const state = chosen( {
			...initialState,
			source: { kind: 'upload', id: 9, label: 'feed.xml' },
		} );
		const typed = reducer( state, {
			type: 'sourceBlockChanged',
			sourceBlock: {
				format: 'xml',
				records: 'rss/channel/item',
				filter: 'title',
			},
		} );

		const applied = reducer( typed, {
			type: 'presetApplied',
			template: {
				...TEMPLATE,
				source: { format: 'xml', records: 'rss/channel/item' },
				rules: { mode: 'upsert' },
			},
			unmatched: [ { role: 'author', label: 'Author', mapping: {} } ],
		} );

		expect( applied.template.source ).toEqual( {
			format: 'xml',
			records: 'rss/channel/item',
			filter: 'title',
		} );
		expect( applied.template.rules ).toEqual( { mode: 'upsert' } );
		expect( applied.meta.key ).toEqual( { origin: 'preset' } );
		expect( applied.suggestion ).toEqual( {
			status: 'done',
			by: 'preset',
		} );
		expect( applied.preset.unmatched ).toHaveLength( 1 );
		expect( presetPending( applied ) ).toBe( false );

		const refused = reducer( state, {
			type: 'presetRefused',
			problem: 'The licence lapsed.',
		} );
		expect( presetPending( refused ) ).toBe( false );
		expect( refused.preset.problem ).toBe( 'The licence lapsed.' );
		expect( refused.suggestion.status ).toBe( 'idle' );
	} );

	it( 'is applied again in place of its rows when the post type changes, and a stale answer is dropped', () => {
		const state = chosen( {
			...initialState,
			source: { kind: 'upload', id: 9, label: 'feed.xml' },
		} );
		const applied = reducer( state, {
			type: 'presetApplied',
			template: TEMPLATE,
			unmatched: [ { role: 'author', label: 'Author', mapping: {} } ],
		} );
		const page = { entity: 'post', postType: 'page' };

		const moved = reducer( applied, {
			type: 'targetChanged',
			target: page,
			postTypesOf: {},
		} );

		expect( moved.template ).toEqual( {
			version: 1,
			source: applied.template.source,
			target: page,
			fields: {},
		} );
		expect( moved.meta ).toEqual( {} );
		expect( moved.preset.applied ).toBe( false );
		expect( moved.preset.unmatched ).toEqual( [] );
		expect( presetPending( moved ) ).toBe( true );
		expect(
			reducer( moved, { type: 'presetApplied', template: TEMPLATE } )
		).toBe( moved );
		const again = reducer( moved, {
			type: 'presetApplied',
			template: { ...TEMPLATE, target: page },
			unmatched: [],
		} );
		expect( again.template.target ).toEqual( page );
		expect( again.preset.applied ).toBe( true );

		// After a refusal the rows are the admin's own: a new post type keeps them.
		const refused = reducer(
			reducer( state, { type: 'presetRefused', problem: 'No.' } ),
			{
				type: 'rowSet',
				row: 'field:post_title',
				mapping: { type: 'text', from: 'title' },
			}
		);
		const kept = reducer( refused, {
			type: 'targetChanged',
			target: page,
			postTypesOf: {},
		} );
		expect( kept.template.fields.post_title ).toEqual( {
			type: 'text',
			from: 'title',
		} );
		expect( presetPending( kept ) ).toBe( false );
	} );

	it( 'is applied again on coming back to a post type, and keeps the rules set on Map', () => {
		const state = chosen( {
			...initialState,
			source: { kind: 'upload', id: 9, label: 'feed.xml' },
		} );
		const applied = reducer(
			reducer( state, {
				type: 'presetApplied',
				template: { ...TEMPLATE, rules: { mode: 'upsert' } },
				unmatched: [],
			} ),
			{
				type: 'rulesChanged',
				patch: { owner: 'feed-posts' },
			}
		);
		const users = reducer( applied, {
			type: 'targetChanged',
			target: { entity: 'user' },
			postTypesOf: {},
		} );
		const mapped = reducer( users, {
			type: 'rowSet',
			row: 'field:meta:nickname',
			mapping: { type: 'text', from: 'title' },
		} );

		const back = reducer( mapped, {
			type: 'targetChanged',
			target: { entity: 'post', postType: 'post' },
			postTypesOf: {},
		} );

		expect( back.template.fields ).toEqual( {} );
		expect( presetPending( back ) ).toBe( true );
		expect( back.template.rules ).toEqual( applied.template.rules );
		const again = reducer( back, {
			type: 'presetApplied',
			template: { ...TEMPLATE, rules: { mode: 'upsert' } },
			unmatched: [],
		} );
		expect( again.template.rules ).toEqual( {
			mode: 'upsert',
			owner: 'feed-posts',
		} );
	} );

	it( 'is dropped by other data or a saved template', () => {
		const state = chosen( {
			...initialState,
			source: { kind: 'upload', id: 9, label: 'feed.xml' },
		} );

		expect(
			reducer( state, {
				type: 'sourceReady',
				source: { kind: 'upload', id: 10, label: 'other.csv' },
				sourceBlock: { format: 'csv' },
			} ).preset
		).toBeNull();
		expect(
			reducer( state, {
				type: 'templateLoaded',
				base: { id: 't1', name: 'Old', template: TEMPLATE },
			} ).preset
		).toBeNull();
	} );
} );


describe( 'Child records', () => {
	it( 'sets the child maps, which the dry run and the saved template carry, and a new dry run is made', () => {
		const children = {
			sessions: {
				from: 'sessions',
				target: { entity: 'post', postType: 'session' },
				key: { from: 'id' },
				fields: { post_title: { type: 'text', from: 'title' } },
				parent: 'meta:_course_id',
			},
		};
		let state = { ...initialState, template: { ...TEMPLATE } };
		state = reducer( state, { type: 'childrenChanged', children } );
		expect( state.template.children ).toBe( children );
		expect( draftOf( state ).children ).toBe( children );
		expect( state.generation ).toBe( initialState.generation + 1 );

		state = reducer( state, {
			type: 'childrenChanged',
			children: undefined,
		} );
		expect( 'children' in state.template ).toBe( false );
	} );
} );
