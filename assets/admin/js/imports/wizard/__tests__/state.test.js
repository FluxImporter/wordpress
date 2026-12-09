import { ownerClash, sameTarget } from '../map/Owner.jsx';
import {
	draftOf,
	initialState,
	mapBlocker,
	mappingNames,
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
