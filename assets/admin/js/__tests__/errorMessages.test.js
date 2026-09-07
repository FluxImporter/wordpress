import { messageForError } from '../settings/errorMessages.js';

describe( 'messageForError', () => {
	it( 'maps every server code to a sentence', () => {
		expect( messageForError( 'range' ) ).toMatch( /out of range/i );
		expect( messageForError( 'invalid' ) ).toMatch( /valid value/i );
		expect( messageForError( 'locked' ) ).toMatch( /wp-config\.php/ );
		expect( messageForError( 'unknown' ) ).toMatch( /not recognised/i );
	} );

	it( 'echoes a code it does not know', () => {
		expect( messageForError( 'weird' ) ).toBe( 'weird' );
	} );
} );
