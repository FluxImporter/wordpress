import { originLabel } from '../words.js';

describe( 'originLabel', () => {
	it( 'names who started a job, an AI agent included', () => {
		expect( originLabel( 'wizard' ) ).toBe( 'Wizard' );
		expect( originLabel( 'schedule' ) ).toBe( 'Schedule' );
		expect( originLabel( 'cli' ) ).toBe( 'WP-CLI' );
		expect( originLabel( 'agent' ) ).toBe( 'AI agent' );
		expect( originLabel( 'api' ) ).toBe( 'REST API' );
	} );
} );
