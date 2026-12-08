import { byName, fromAi } from '../map/suggest.js';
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

	it( 'drops the AI answer for them too', () => {
		const answer = {
			unique_fields: [ 'sku' ],
			mappings: [
				{ destination: 'post_author', source: 'author' },
				{ destination: 'post_parent', source: 'parent' },
				{ destination: 'post_excerpt', source: 'summary' },
			],
		};

		expect( rows( fromAi( answer, posts ) ) ).toEqual( [
			'key',
			'field:post_excerpt',
		] );
		expect(
			rows(
				fromAi(
					{ mappings: [ { destination: 'role', source: 'role' } ] },
					users
				)
			)
		).toEqual( [] );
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
