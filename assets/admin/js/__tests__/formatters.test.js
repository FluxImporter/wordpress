import {
	formatEntityType,
	formatSourceType,
	getStatusChipClasses,
} from '../shared/formatters.js';

describe( 'formatters', () => {
	describe( 'formatEntityType', () => {
		it.each( [
			[ 'post', 'Post' ],
			[ 'user', 'User' ],
			[ 'term', 'Term' ],
			[ 'something-else', 'something-else' ],
		] )( 'formats %s as %s', ( input, expected ) => {
			expect( formatEntityType( input ) ).toBe( expected );
		} );
	} );

	describe( 'formatSourceType', () => {
		it.each( [
			[ 'api', 'API' ],
			[ 'file', 'File' ],
			[ 'xml', 'XML' ],
			[ 'csv', 'CSV' ],
		] )( 'formats %s as %s', ( input, expected ) => {
			expect( formatSourceType( input ) ).toBe( expected );
		} );
	} );

	describe( 'getStatusChipClasses', () => {
		it.each( [
			[ 'draft', 'bg-yellow-50 text-yellow-600' ],
			[ 'published', 'bg-green-50 text-green-600' ],
			[ 'archived', 'bg-blue-50 text-blue-600' ],
			[ 'error', 'bg-red-50 text-red-600' ],
			[ 'unknown', 'bg-gray-50 text-gray-600' ],
		] )( 'maps %s to the right palette', ( status, expected ) => {
			expect( getStatusChipClasses( status ) ).toBe( expected );
		} );
	} );
} );
