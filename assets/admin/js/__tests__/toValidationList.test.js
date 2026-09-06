import { toValidationList } from '../shared/toValidationList.js';

describe( 'toValidationList', () => {
	it( 'renders the field-keyed object the server actually sends', () => {
		expect(
			toValidationList( {
				unique_field: 'required',
				post_type: 'required',
			} )
		).toEqual( [ 'unique_field: required', 'post_type: required' ] );
	} );

	it( 'passes an array of reasons through as strings', () => {
		expect( toValidationList( [ 'a', 2 ] ) ).toEqual( [ 'a', '2' ] );
	} );

	it( 'returns an empty list for null and undefined', () => {
		expect( toValidationList( null ) ).toEqual( [] );
		expect( toValidationList( undefined ) ).toEqual( [] );
	} );
} );
