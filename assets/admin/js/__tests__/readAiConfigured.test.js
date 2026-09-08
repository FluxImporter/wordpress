import { readAiConfigured } from '../shared/readAiConfigured.js';

describe( 'readAiConfigured', () => {
	it.each( [ [ true ], [ 1 ], [ '1' ] ] )(
		'treats %p as configured',
		( value ) => {
			expect( readAiConfigured( { aiConfigured: value } ) ).toBe( true );
		}
	);

	it.each( [ [ false ], [ '' ], [ '0' ], [ 0 ], [ undefined ] ] )(
		'treats %p as not configured',
		( value ) => {
			expect( readAiConfigured( { aiConfigured: value } ) ).toBe( false );
		}
	);

	it( 'treats a config with no aiConfigured key as not configured', () => {
		expect( readAiConfigured( {} ) ).toBe( false );
	} );

	it( 'defaults to window.fluxImporterMain', () => {
		window.fluxImporterMain = { aiConfigured: '1' };
		expect( readAiConfigured() ).toBe( true );
	} );
} );
