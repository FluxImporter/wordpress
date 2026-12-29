import {
	carries,
	DRAFT_MODE,
	DRAFT_MODES,
	guardKeyOf,
	guardOf,
	PUBLISH_GUARDS,
	PUBLISH_WARNING_KINDS,
	withoutGuard,
} from '../publishWarning.js';

/**
 * The draft modes (`connectors.md` §2.18.5, D72): a source set to read unpublished content is
 * looked up by `DRAFT_MODE`, and its guard has no filter, so no filter carries it.
 */
describe( 'The publish guard of a source in a draft mode', () => {
	it( 'is found by the mode, and by the resource otherwise', () => {
		expect( guardKeyOf( 'sanity', { perspective: 'drafts' } ) ).toBe(
			DRAFT_MODE
		);
		expect( guardKeyOf( 'strapi', { status: 'draft' } ) ).toBe(
			DRAFT_MODE
		);
		expect( guardKeyOf( 'ghost', { status: 'all' } ) ).toBe( DRAFT_MODE );
		expect( guardKeyOf( 'contentful', { api: 'preview' } ) ).toBe(
			DRAFT_MODE
		);
		expect( guardKeyOf( 'notion', { archived: true } ) ).toBe( DRAFT_MODE );

		expect( guardKeyOf( 'sanity', { perspective: 'published' } ) ).toBe(
			'products'
		);
		expect( guardKeyOf( 'sanity', {} ) ).toBe( 'products' );
		expect( guardKeyOf( 'sanity', null ) ).toBe( 'products' );
		expect( guardKeyOf( 'notion', { archived: 'true' } ) ).toBe(
			'products'
		);
		expect( guardKeyOf( 'strapi', { status: 'all' } ) ).toBe( 'products' );
		expect(
			guardKeyOf( 'shopify', { status: 'draft', resource: 'pages' } )
		).toBe( 'pages' );
		expect( guardKeyOf( 'constructor', { key: 'x' } ) ).toBe( 'products' );
		expect( guardKeyOf( undefined, { archived: true } ) ).toBe(
			'products'
		);
	} );

	it( 'warns in the mode’s words, with no filter and no note', () => {
		for ( const kind of Object.keys( DRAFT_MODES ) ) {
			expect( PUBLISH_WARNING_KINDS ).toContain( kind );
			const guard = guardOf( kind, DRAFT_MODE );
			expect( guard.filter ).toBeNull();
			expect( guard.note ).toBeNull();
			expect( guard.warning ).toMatch( /^This job publishes / );
			// The published mode has no guard.
			expect( guardOf( kind, 'products' ) ).toBeNull();
		}
		expect( PUBLISH_GUARDS.sanity[ DRAFT_MODE ].warning ).toBe(
			'This job publishes Sanity documents read with drafts. Drafts and unpublished changes at the source can be published here. Keep publish off, or read published documents only.'
		);
	} );

	it( 'is carried by no filter, even an empty one', () => {
		expect( carries( null, null ) ).toBe( false );
		expect( carries( '', null ) ).toBe( false );
		expect( carries( '', '' ) ).toBe( false );
		expect( carries( "(a = 1) and status = 'ACTIVE'", null ) ).toBe(
			false
		);
		expect( carries( "status = 'ACTIVE'", "status = 'ACTIVE'" ) ).toBe(
			true
		);
	} );

	it( 'leaves a filter as it is when taking out an inserted guard', () => {
		expect( withoutGuard( "(a = 1) and status = 'ACTIVE'" ) ).toBe(
			'a = 1'
		);
		expect( withoutGuard( 'a = 1' ) ).toBe( 'a = 1' );
		expect( withoutGuard( '' ) ).toBe( '' );
	} );
} );
