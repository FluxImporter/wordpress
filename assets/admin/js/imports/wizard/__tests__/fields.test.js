import { typeLabel, typesFor } from '../fields.js';

describe( 'typesFor', () => {
	it( 'offers linked posts for a post parent and a post custom field', () => {
		expect( typesFor( 'post', 'post_parent' ) ).toContain( 'reference' );
		expect( typesFor( 'post', 'meta:related' ) ).toContain( 'reference' );
		expect( typesFor( 'post', 'acf:related' ) ).toContain( 'reference' );
	} );

	it( 'keeps it from other core fields and from users and terms', () => {
		expect( typesFor( 'post', 'post_title' ) ).not.toContain( 'reference' );
		expect( typesFor( 'post', 'post_author' ) ).not.toContain(
			'reference'
		);
		expect( typesFor( 'user', 'meta:friends' ) ).not.toContain(
			'reference'
		);
		expect( typesFor( 'term', 'parent' ) ).not.toContain( 'reference' );
	} );

	it( 'names the type', () => {
		expect( typeLabel( 'reference' ) ).toBe( 'Linked posts' );
	} );
} );
