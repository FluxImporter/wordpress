import { draftOf, initialState, mappingNames } from '../state.js';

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
