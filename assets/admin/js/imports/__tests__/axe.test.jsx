jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import { act, render, screen } from '@testing-library/react';
import { axe, toHaveNoViolations } from 'jest-axe';
import { Home } from '../home/Home.jsx';
import { RecordCounts } from '../ui/RecordCounts.jsx';
import { LoadFailed, LoadingRows, SiteLocked } from '../ui/states.jsx';
import { When } from '../ui/When.jsx';

expect.extend( toHaveNoViolations );

/**
 * Runs axe inside `act`: the tabs settle their focus state on the next frame, and an
 * update outside `act` is a console error.
 *
 * @param {HTMLElement} container The rendered page.
 * @return {Promise<Object>} axe's results.
 */
async function audit( container ) {
	let results;
	await act( async () => {
		results = await axe( container );
	} );
	return results;
}

const rows = ( n ) => ( {
	items: Array.from( { length: n }, ( _, i ) => ( { id: `${ i }` } ) ),
	hasMore: false,
} );

function answer( lists ) {
	apiFetch.mockImplementation( ( { path } ) =>
		Promise.resolve( lists[ path.replace( /^\/flux-importer\/v1\//, '' ) ] )
	);
}

describe( 'Imports home accessibility', () => {
	beforeEach( () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=flux-importer'
		);
	} );

	it( 'has no axe violations', async () => {
		for ( const tab of [ 'jobs', 'templates', 'sources', 'schedules' ] ) {
			answer( {
				jobs: rows( 0 ),
				templates: rows( 0 ),
				sources: rows( 0 ),
				schedules: rows( 0 ),
			} );
			window.history.replaceState(
				null,
				'',
				`/wp-admin/admin.php?page=flux-importer&tab=${ tab }`
			);
			const { container, unmount } = render( <Home /> );
			// The empty state's heading; the Sources tab adds its Credentials heading.
			await screen.findAllByRole( 'heading', { level: 2 } );
			expect( await audit( container ) ).toHaveNoViolations();
			unmount();
		}

		answer( {
			jobs: rows( 3 ),
			templates: rows( 2 ),
			sources: rows( 1 ),
			schedules: rows( 1 ),
		} );
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=flux-importer'
		);
		const loaded = render( <Home /> );
		await screen.findByText(
			( _, el ) => el?.tagName === 'P' && el.textContent === '3 imports'
		);
		expect( await audit( loaded.container ) ).toHaveNoViolations();
		loaded.unmount();

		const parts = render(
			<div>
				<LoadingRows label="Loading the imports" />
				<LoadFailed
					title="Imports could not be loaded."
					error={ { code: 'fetch_error' } }
					onRetry={ () => {} }
				/>
				<SiteLocked kind="import" />
				<SiteLocked kind="export" />
				<RecordCounts counts={ { created: 2, failed: 1 } } />
				<When iso="2026-11-30T18:38:00Z" />
			</div>
		);
		expect( await audit( parts.container ) ).toHaveNoViolations();
	} );
} );
