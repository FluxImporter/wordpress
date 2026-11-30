import { render, screen } from '@testing-library/react';
import { When, whenLabel } from '../When.jsx';

const NOW = Date.parse( '2026-12-01T10:00:00Z' );

describe( 'When', () => {
	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'formats times in UTC with Today', () => {
		jest.useFakeTimers( { now: NOW } );
		// 23:30 at UTC-5 on 30 Nov is 04:30 UTC on 1 Dec: today, whatever the zone.
		render( <When iso="2026-11-30T23:30:00-05:00" /> );

		const time = screen.getByText( ( _, el ) => el?.tagName === 'TIME' );
		expect( time ).toHaveAttribute(
			'dateTime',
			'2026-11-30T23:30:00-05:00'
		);
		expect( time.firstChild.textContent ).toBe( 'Today 04:30 UTC' );
		// The exact value, on the 24-hour clock, as the tooltip and for screen readers.
		expect( time.getAttribute( 'title' ) ).toMatch( /04:30:00 UTC$/ );
		expect( time ).toHaveTextContent( time.getAttribute( 'title' ) );
	} );

	it( 'says Yesterday, then the date, then the year', () => {
		expect( whenLabel( '2026-12-01T00:05:00Z', NOW, 'en' ) ).toBe(
			'Today 00:05 UTC'
		);
		expect( whenLabel( '2026-11-30T18:38:00Z', NOW, 'en' ) ).toBe(
			'Yesterday 18:38 UTC'
		);
		expect( whenLabel( '2026-11-24T18:38:00Z', NOW, 'en' ) ).toBe(
			'Nov 24 18:38 UTC'
		);
		expect( whenLabel( '2025-11-24T18:38:00Z', NOW, 'en-GB' ) ).toBe(
			'24 Nov 2025 18:38 UTC'
		);
	} );

	it( 'leaves text that is not a time as it is', () => {
		expect( whenLabel( 'soon', NOW, 'en' ) ).toBe( 'soon' );
	} );
} );
