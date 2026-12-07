jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import {
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { Home } from '../Home.jsx';

const NO_ROUTE = {
	code: 'rest_no_route',
	message: 'No route was found matching the URL and request method.',
	data: { status: 404 },
};
const OFFLINE = { code: 'fetch_error', message: 'You are probably offline.' };
const FORBIDDEN = {
	code: 'rest_forbidden',
	message: 'Sorry, you are not allowed to do that.',
	data: { status: 403 },
};

/**
 * Matches the element whose whole text is `text`, across its child elements.
 *
 * @param {string} tag  The element's tag name.
 * @param {string} text Its text.
 * @return {Function} A Testing Library text matcher.
 */
const whole = ( tag, text ) => ( _, el ) =>
	el?.tagName === tag && el.textContent === text;

const rows = ( n, extra = {} ) =>
	Array.from( { length: n }, ( _, i ) => ( { id: `id-${ i }`, ...extra } ) );

/**
 * A list route's answer in EmDash's paged shape (Ruling 9).
 *
 * @param {Object[]} items The page's rows.
 * @param {Object}   more  Other keys: `hasMore`, `cursor`, `total`.
 * @return {Object} The answer.
 */
const page = ( items, more = {} ) => ( { items, hasMore: false, ...more } );

/**
 * Answers each list route from `routes`, keyed by the route after the namespace.
 * A value under `reject` rejects as apiFetch does; anything missing is the
 * "route does not exist yet" 404.
 *
 * @param {Object} routes Answers by route.
 */
function answer( routes ) {
	apiFetch.mockImplementation( ( { path } ) => {
		const route = path.replace( /^\/flux-importer\/v1\//, '' );
		if ( ! ( route in routes ) ) {
			return Promise.reject( NO_ROUTE );
		}
		const value = routes[ route ];
		if ( value && value.reject ) {
			return Promise.reject( value.reject );
		}
		return Promise.resolve( value );
	} );
}

const EMPTY = {
	jobs: page( [] ),
	templates: page( [] ),
	sources: page( [] ),
	schedules: page( [] ),
};

function openAt( search ) {
	window.history.replaceState( null, '', `/wp-admin/admin.php${ search }` );
}

beforeEach( () => {
	apiFetch.mockReset();
	openAt( '?page=flux-importer' );
} );

/** The alerts that say something: the Jobs tab keeps an empty one mounted for what it says later. */
const alerts = () =>
	screen.queryAllByRole( 'alert' ).filter( ( a ) => '' !== a.textContent );

/**
 * Waits for an alert that says something.
 *
 * @return {Promise<HTMLElement>} The first one.
 */
const findAlert = () =>
	waitFor( () => {
		const [ alert ] = alerts();
		expect( alert ).toBeDefined();
		return alert;
	} );

describe( 'Home', () => {
	it( 'renders four tabs with counts', async () => {
		answer( {
			jobs: page( [
				...rows( 21, { status: 'completed' } ),
				{ id: 'r', status: 'running' },
				{ id: 'f', status: 'failed' },
			] ),
			templates: page( rows( 3 ) ),
			sources: page( rows( 2 ) ),
			schedules: page( rows( 1 ) ),
		} );
		render( <Home /> );

		const counts = {
			Jobs: '23',
			Templates: '3',
			Sources: '2',
			Schedules: '1',
		};
		for ( const [ name, count ] of Object.entries( counts ) ) {
			const tab = await screen.findByRole( 'tab', { name } );
			await waitFor( () => expect( tab ).toHaveTextContent( count ) );
		}
		expect( screen.getAllByRole( 'tab' ) ).toHaveLength( 4 );
		expect(
			screen.getByRole( 'heading', { level: 1, name: 'Imports' } )
		).toBeInTheDocument();
		// New import opens the wizard (Task 15).
		expect(
			screen.getByRole( 'link', { name: 'New import' } )
		).toHaveAttribute( 'href', 'admin.php?page=flux-importer&view=new' );
		// The summary line says the count in words, zero parts dropped.
		expect(
			await screen.findByText(
				whole( 'P', '23 imports · 1 running · 1 failed' )
			)
		).toBeInTheDocument();
	} );

	it( 'keeps the tab in the URL', async () => {
		answer( EMPTY );
		openAt( '?page=flux-importer&tab=sources' );
		render( <Home /> );

		const sources = await screen.findByRole( 'tab', { name: 'Sources' } );
		expect( sources ).toHaveAttribute( 'aria-selected', 'true' );

		fireEvent.click( screen.getByRole( 'tab', { name: 'Templates' } ) );

		await waitFor( () =>
			expect(
				screen.getByRole( 'tab', { name: 'Templates' } )
			).toHaveAttribute( 'aria-selected', 'true' )
		);
		const params = new URLSearchParams( window.location.search );
		expect( params.get( 'tab' ) ).toBe( 'templates' );
		expect( params.get( 'page' ) ).toBe( 'flux-importer' );
	} );

	it( 'opens Jobs for an unknown tab', async () => {
		answer( EMPTY );
		openAt( '?page=flux-importer&tab=nope' );
		render( <Home /> );

		expect(
			await screen.findByRole( 'tab', { name: 'Jobs' } )
		).toHaveAttribute( 'aria-selected', 'true' );
	} );

	it( 'shows the empty state copy for no imports', async () => {
		answer( EMPTY );
		render( <Home /> );

		expect(
			await screen.findByRole( 'heading', { name: 'No imports yet' } )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'Bring in a CSV, JSON, XML or Excel file, or a URL feed. Every run shows up here.'
			)
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'New import' } )
		).toHaveAttribute( 'href', 'admin.php?page=flux-importer&view=new' );
	} );

	it( 'shows the empty state when the route does not exist yet', async () => {
		answer( {} );
		render( <Home /> );

		expect(
			await screen.findByRole( 'heading', { name: 'No imports yet' } )
		).toBeInTheDocument();
		expect( alerts() ).toHaveLength( 0 );
		await waitFor( () =>
			expect(
				screen.getByRole( 'tab', { name: 'Jobs' } )
			).toHaveTextContent( '0' )
		);
	} );

	it( 'shows the failed state with Try again', async () => {
		answer( { ...EMPTY, jobs: { reject: OFFLINE } } );
		render( <Home /> );

		const alert = await findAlert();
		expect( alert ).toHaveTextContent(
			'Imports could not be loaded. The server did not answer. Your imports are not affected.'
		);
		expect(
			screen.queryByRole( 'heading', { name: 'No imports yet' } )
		).not.toBeInTheDocument();

		answer( EMPTY );
		fireEvent.click(
			within( alert ).getByRole( 'button', { name: 'Try again' } )
		);

		expect(
			await screen.findByRole( 'heading', { name: 'No imports yet' } )
		).toBeInTheDocument();
		expect( alerts() ).toHaveLength( 0 );
	} );

	it( 'says which HTTP error the server answered', async () => {
		answer( {
			...EMPTY,
			jobs: {
				reject: {
					code: 'internal_server_error',
					message: 'Secret detail',
					data: { status: 500 },
				},
			},
		} );
		render( <Home /> );

		const alert = await findAlert();
		expect( alert ).toHaveTextContent( 'The server answered HTTP 500.' );
		expect( alert ).not.toHaveTextContent( 'Secret detail' );
	} );

	it( 'shows the loading state while a list is read', async () => {
		apiFetch.mockImplementation( () => new Promise( () => {} ) );
		render( <Home /> );

		const status = await screen.findByRole( 'status', {
			name: 'Loading the imports',
		} );
		expect( status ).toHaveAttribute( 'aria-busy', 'true' );
	} );

	it( 'shows Forbidden on a 403', async () => {
		answer( { ...EMPTY, jobs: { reject: FORBIDDEN } } );
		render( <Home /> );

		expect(
			await screen.findByText( 'Only administrators can import.' )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'tablist' ) ).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'link', { name: 'New import' } )
		).not.toBeInTheDocument();
	} );

	it( 'shows the Pro line in the Sources empty state', async () => {
		answer( EMPTY );
		openAt( '?page=flux-importer&tab=sources' );
		render( <Home /> );

		expect(
			await screen.findByRole( 'heading', { name: 'No URL sources yet' } )
		).toBeInTheDocument();
		const line = screen.getByText( /sources come with/, { selector: 'p' } );
		// What is seen; the link also tells screen readers it opens a new tab.
		const seen = line.cloneNode( true );
		seen.querySelectorAll( '.screen-reader-text' ).forEach( ( el ) =>
			el.remove()
		);
		expect( seen.textContent ).toBe(
			'FTP, FTPS, SFTP and SQL Server sources come with Flux Importer Pro.'
		);
		const link = within( line ).getByRole( 'link', {
			name: /Flux Importer Pro/,
		} );
		expect( link ).toHaveAttribute(
			'href',
			'https://www.fluximporter.com/pricing/'
		);
		expect( link ).toHaveAttribute( 'target', '_blank' );
		expect( link ).toHaveAttribute( 'rel', 'noopener noreferrer' );
	} );

	it( 'mentions Pro nowhere but the Sources empty state', async () => {
		answer( { ...EMPTY, sources: page( rows( 2 ) ) } );
		openAt( '?page=flux-importer&tab=sources' );
		const { container } = render( <Home /> );

		expect(
			await screen.findByText( whole( 'P', '2 URL sources' ) )
		).toBeInTheDocument();
		expect( container ).not.toHaveTextContent( /Pro\b/ );

		for ( const name of [ 'Jobs', 'Templates', 'Schedules' ] ) {
			fireEvent.click( screen.getByRole( 'tab', { name } ) );
			await waitFor( () =>
				expect( screen.getByRole( 'tab', { name } ) ).toHaveAttribute(
					'aria-selected',
					'true'
				)
			);
			expect( container ).not.toHaveTextContent( /Pro\b/ );
		}
	} );

	it( 'lists what a schedule still needs', async () => {
		answer( { ...EMPTY, templates: page( rows( 1 ) ) } );
		openAt( '?page=flux-importer&tab=schedules' );
		render( <Home /> );

		expect(
			await screen.findByRole( 'heading', { name: 'No schedules yet' } )
		).toBeInTheDocument();
		expect(
			await screen.findByText( '1 template saved' )
		).toBeInTheDocument();
		expect( screen.getByText( 'No URL source yet' ) ).toBeInTheDocument();
	} );

	it( 'counts from total when the answer gives one', async () => {
		answer( {
			...EMPTY,
			templates: page( rows( 2 ), {
				hasMore: true,
				cursor: 'c2',
				total: 40,
			} ),
		} );
		openAt( '?page=flux-importer&tab=templates' );
		render( <Home /> );

		expect(
			await screen.findByText(
				whole(
					'P',
					'40 templates · saved mappings you can reuse or share'
				)
			)
		).toBeInTheDocument();
		await waitFor( () =>
			expect(
				screen.getByRole( 'tab', { name: 'Templates' } )
			).toHaveTextContent( '40' )
		);
	} );

	it( 'counts the page when the answer has no total', async () => {
		answer( { ...EMPTY, templates: page( rows( 2 ), { hasMore: true } ) } );
		render( <Home /> );

		await waitFor( () =>
			expect(
				screen.getByRole( 'tab', { name: 'Templates' } )
			).toHaveTextContent( '2' )
		);
	} );

	it( 'fails a list answered in the old bare-array shape', async () => {
		answer( { ...EMPTY, jobs: rows( 2 ) } );
		render( <Home /> );

		const alert = await findAlert();
		expect( alert ).toHaveTextContent( 'Imports could not be loaded.' );
		// It answered, so "did not answer" would be wrong (Task 14 review).
		expect( alert ).toHaveTextContent(
			'The server answered, but not with a list.'
		);
	} );

	it( 'says a page that is not JSON is not a list', async () => {
		answer( {
			...EMPTY,
			jobs: {
				reject: {
					code: 'invalid_json',
					message: 'The response is not a valid JSON response.',
				},
			},
		} );
		render( <Home /> );

		expect( await findAlert() ).toHaveTextContent(
			'The server answered, but not with a list.'
		);
	} );

	it( 'offers the wizard from the Templates empty state', async () => {
		answer( EMPTY );
		openAt( '?page=flux-importer&tab=templates' );
		render( <Home /> );

		expect(
			await screen.findByRole( 'heading', { name: 'No templates yet' } )
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'Save one from the wizard: tick Save as template under Options in Map.'
			)
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'Open the wizard' } )
		).toHaveAttribute( 'href', 'admin.php?page=flux-importer&view=new' );
	} );
} );
