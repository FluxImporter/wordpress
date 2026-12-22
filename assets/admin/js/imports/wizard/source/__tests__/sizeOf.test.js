import { sizeOf } from '../tabs.jsx';

describe( 'sizeOf', () => {
	it( 'says byte for one and bytes for any other count', () => {
		expect( sizeOf( 1 ) ).toBe( '1 byte' );
		expect( sizeOf( 0 ) ).toBe( '0 bytes' );
		expect( sizeOf( 606 ) ).toBe( '606 bytes' );
		expect( sizeOf( 1023 ) ).toBe( '1,023 bytes' );
	} );

	it( 'says KB and MB from 1,024 bytes', () => {
		expect( sizeOf( 1024 ) ).toBe( '1 KB' );
		expect( sizeOf( 2_500_000 ) ).toBe( '2.4 MB' );
	} );
} );
