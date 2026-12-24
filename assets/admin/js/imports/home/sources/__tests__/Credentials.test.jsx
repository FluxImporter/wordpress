jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import { axe, toHaveNoViolations } from 'jest-axe';
import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { SourcesTab } from '../SourcesTab.jsx';

expect.extend( toHaveNoViolations );

async function audit( node ) {
	let results;
	await act( async () => {
		results = await axe( node );
	} );
	return results;
}

/** A value that must never be on the page once it is sent. */
const VALUE = 'sk_live_n3ver-shown';

const FEED = {
	id: 's1',
	name: 'Shop feed',
	url: 'https://feeds.example.com/a.csv',
	credential: 'shop-key',
};

const FILES = {
	id: 's2',
	name: 'Nightly files',
	kind: 'test-files',
	config: { host: 'files.example.com', credentials: { password: 'gone' } },
};

const SAVED = [
	{ name: 'shop-key', kind: 'header', header: 'X-Api-Key', sources: 1 },
	{ name: 'sftp-key', kind: 'secret', sources: 0, needsValue: true },
];

function ready( items ) {
	return {
		status: 'ready',
		items,
		total: items.length,
		error: null,
		retry: jest.fn(),
		refresh: jest.fn(),
	};
}

/**
 * Answers the routes the tab reads and records every write.
 *
 * @param {Object} over Answers by `METHOD path`, each a function of the request.
 * @return {Object[]} The writes, `{key, data}`.
 */
function answer( over = {} ) {
	const writes = [];
	apiFetch.mockImplementation( ( { path, method = 'GET', data } ) => {
		const key = `${ method } ${ path.replace( '/flux-importer/v1/', '' ) }`;
		if ( 'GET' !== method ) {
			writes.push( { key, data } );
		}
		if ( over[ key ] ) {
			return over[ key ]( data );
		}
		if ( 'GET sources/kinds' === key ) {
			return Promise.resolve( { kinds: [] } );
		}
		if ( 'GET credentials' === key ) {
			return Promise.resolve( { items: SAVED, total: SAVED.length } );
		}
		if ( key.startsWith( 'PUT credentials/' ) ) {
			return Promise.resolve( { name: key.slice( 16 ), kind: 'header' } );
		}
		if ( key.startsWith( 'DELETE credentials/' ) ) {
			return Promise.resolve( { deleted: true } );
		}
		return Promise.reject( { code: 'rest_no_route' } );
	} );
	return writes;
}

async function section() {
	const region = await screen.findByRole( 'region', {
		name: 'Credentials',
	} );
	await within( region ).findByText( 'shop-key' );
	return region;
}

beforeEach( () => {
	apiFetch.mockReset();
} );

describe( 'Credentials', () => {
	it( 'lists names, how each is sent and its use, never a value', async () => {
		answer();
		render( <SourcesTab list={ ready( [ FEED, FILES ] ) } /> );
		const region = await section();
		const rows = within( region ).getAllByRole( 'row' ).slice( 1 );
		expect( rows[ 0 ] ).toHaveTextContent( 'shop-key' );
		expect( rows[ 0 ] ).toHaveTextContent( 'Sent in the X-Api-Key header' );
		expect( rows[ 0 ] ).toHaveTextContent( 'Used by 1 source' );
		expect( rows[ 0 ] ).toHaveTextContent( '••••••••' );
		expect( rows[ 0 ] ).toHaveTextContent( 'Value hidden' );
		expect( rows[ 1 ] ).toHaveTextContent(
			'Secret, for connectors such as SFTP'
		);
		expect( rows[ 1 ] ).toHaveTextContent( 'Not used yet' );
		expect( rows[ 1 ] ).toHaveTextContent(
			'Its value can no longer be read on this site: replace it.'
		);

		// The sources' table names each one's credentials; one no longer saved says so.
		const sources = screen.getAllByRole( 'table' )[ 0 ];
		expect( within( sources ).getByText( 'shop-key' ) ).toBeInTheDocument();
		expect(
			within( sources ).getByText( 'gone (missing)' )
		).toBeInTheDocument();
	} );

	it( 'adds a header credential, sends the value once and clears it', async () => {
		const writes = answer();
		render( <SourcesTab list={ ready( [] ) } /> );
		const region = await section();
		fireEvent.click(
			within( region ).getByRole( 'button', { name: 'Add a credential' } )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Add a credential',
		} );
		const save = within( dialog ).getByRole( 'button', {
			name: 'Save credential',
		} );
		fireEvent.change( within( dialog ).getByLabelText( 'Name' ), {
			target: { value: 'shop-key' },
		} );
		// A name already saved is replaced on its row, not here.
		expect(
			within( dialog ).getByText(
				'A credential with this name exists: use Replace on its row.'
			)
		).toBeInTheDocument();
		fireEvent.change( within( dialog ).getByLabelText( 'Name' ), {
			target: { value: 'api-token' },
		} );
		fireEvent.change( within( dialog ).getByLabelText( 'Header' ), {
			target: { value: 'Authorization' },
		} );
		const value = within( dialog ).getByLabelText( 'Value' );
		expect( value ).toHaveAttribute( 'type', 'password' );
		expect( save ).toBeDisabled();
		fireEvent.change( value, { target: { value: VALUE } } );
		expect( save ).toBeEnabled();
		fireEvent.click( save );

		await within( region ).findByText( 'Saved the credential api-token.' );
		expect( writes ).toEqual( [
			{
				key: 'PUT credentials/api-token',
				data: { header: 'Authorization', value: VALUE },
			},
		] );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( document.body ).not.toHaveTextContent( VALUE );
		expect(
			[ ...document.querySelectorAll( 'input, textarea' ) ].some(
				( i ) => i.value === VALUE
			)
		).toBe( false );
	} );

	it( 'adds a secret from several lines', async () => {
		const writes = answer();
		render( <SourcesTab list={ ready( [] ) } /> );
		const region = await section();
		fireEvent.click(
			within( region ).getByRole( 'button', { name: 'Add a credential' } )
		);
		const dialog = screen.getByRole( 'dialog' );
		fireEvent.click(
			within( dialog ).getByRole( 'radio', { name: 'Secret' } )
		);
		expect( within( dialog ).queryByLabelText( 'Header' ) ).toBeNull();
		fireEvent.change( within( dialog ).getByLabelText( 'Name' ), {
			target: { value: 'deploy-key' },
		} );
		const pem = '-----BEGIN KEY-----\nabc\n-----END KEY-----\n';
		const value = within( dialog ).getByLabelText( 'Value' );
		expect( value.tagName ).toBe( 'TEXTAREA' );
		fireEvent.change( value, { target: { value: pem } } );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Save credential' } )
		);
		await within( region ).findByText( 'Saved the credential deploy-key.' );
		expect( writes ).toEqual( [
			{
				key: 'PUT credentials/deploy-key',
				data: { kind: 'secret', value: pem },
			},
		] );
	} );

	it( 'replaces a credential: the name is fixed, the value empty, and a refusal clears it too', async () => {
		const writes = answer( {
			'PUT credentials/shop-key': () =>
				Promise.reject( {
					code: 'invalid_credential',
					message: 'This header cannot hold a credential',
				} ),
		} );
		render( <SourcesTab list={ ready( [ FEED ] ) } /> );
		const region = await section();
		fireEvent.click(
			within( region ).getByRole( 'button', {
				name: 'Replace the credential shop-key',
			} )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Replace the credential shop-key',
		} );
		const name = within( dialog ).getByLabelText( 'Name' );
		expect( name ).toHaveValue( 'shop-key' );
		expect( name ).toHaveAttribute( 'readonly' );
		expect( within( dialog ).queryByRole( 'radio' ) ).toBeNull();
		expect( within( dialog ).getByLabelText( 'Header' ) ).toHaveValue(
			'X-Api-Key'
		);
		const value = within( dialog ).getByLabelText( 'Value' );
		expect( value ).toHaveValue( '' );
		await waitFor( () => expect( value ).toHaveFocus() );

		fireEvent.change( within( dialog ).getByLabelText( 'Header' ), {
			target: { value: 'Cookie' },
		} );
		fireEvent.change( value, { target: { value: VALUE } } );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Save credential' } )
		);
		await within( dialog ).findByText(
			'This header cannot hold a credential'
		);
		expect( value ).toHaveValue( '' );
		expect( writes ).toEqual( [
			{
				key: 'PUT credentials/shop-key',
				data: { header: 'Cookie', value: VALUE },
			},
		] );
		expect( document.body ).not.toHaveTextContent( VALUE );
	} );

	it( 'deletes a credential no source uses without forcing it', async () => {
		const writes = answer();
		render( <SourcesTab list={ ready( [ FEED ] ) } /> );
		const region = await section();
		fireEvent.click(
			within( region ).getByRole( 'button', {
				name: 'Delete the credential sftp-key',
			} )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Delete the credential sftp-key',
		} );
		expect(
			within( dialog ).getByText( 'No source uses it.' )
		).toBeInTheDocument();
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);
		await within( region ).findByText( 'Deleted the credential sftp-key.' );
		expect( writes ).toEqual( [
			{ key: 'DELETE credentials/sftp-key', data: undefined },
		] );
	} );

	it( 'names the sources a credential in use breaks, then forces the delete', async () => {
		const writes = answer();
		render( <SourcesTab list={ ready( [ FEED ] ) } /> );
		const region = await section();
		fireEvent.click(
			within( region ).getByRole( 'button', {
				name: 'Delete the credential shop-key',
			} )
		);
		const dialog = screen.getByRole( 'dialog' );
		expect(
			within( dialog ).getByText(
				'Sources that use it: Shop feed. Their fetches will fail until the credential is set again, and schedules that read them will pause.'
			)
		).toBeInTheDocument();
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);
		await within( region ).findByText( 'Deleted the credential shop-key.' );
		expect( writes ).toEqual( [
			{ key: 'DELETE credentials/shop-key?force=true', data: undefined },
		] );
	} );

	it( 'keeps the dialog open with the reason when the delete fails', async () => {
		answer( {
			'DELETE credentials/sftp-key': () =>
				Promise.reject( {
					code: 'credential_not_found',
					message: 'Credential "sftp-key" not found',
				} ),
		} );
		render( <SourcesTab list={ ready( [] ) } /> );
		const region = await section();
		fireEvent.click(
			within( region ).getByRole( 'button', {
				name: 'Delete the credential sftp-key',
			} )
		);
		const dialog = screen.getByRole( 'dialog' );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);
		expect(
			await within( dialog ).findByRole( 'alert' )
		).toHaveTextContent( 'Credential "sftp-key" not found' );
	} );

	it( 'offers only header credentials to a URL source, with their header', async () => {
		answer();
		render( <SourcesTab list={ ready( [] ) } /> );
		await section();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a source' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Add a source',
		} );
		const select = within( dialog ).getByLabelText( 'Credential' );
		await waitFor( () =>
			expect(
				[ ...select.querySelectorAll( 'option' ) ].map(
					( o ) => o.textContent
				)
			).toEqual( [ 'No credential', 'shop-key (X-Api-Key)' ] )
		);
	} );

	it( 'shows the in-use warning the route answers when the tab did not know, then forces the delete', async () => {
		let refused = false;
		const writes = answer( {
			'DELETE credentials/sftp-key': () => {
				if ( refused ) {
					return Promise.reject( { code: 'unexpected' } );
				}
				refused = true;
				return Promise.reject( {
					code: 'credential_in_use',
					message:
						'Sources use this credential: Night SFTP. …; send force to delete it',
					data: { status: 409, sources: [ 'Night SFTP' ] },
				} );
			},
			'DELETE credentials/sftp-key?force=true': () =>
				Promise.resolve( { deleted: true } ),
		} );
		const list = ready( [ FEED ] );
		render( <SourcesTab list={ list } /> );
		const region = await section();
		fireEvent.click(
			within( region ).getByRole( 'button', {
				name: 'Delete the credential sftp-key',
			} )
		);
		const dialog = screen.getByRole( 'dialog' );
		expect(
			within( dialog ).getByText( 'No source uses it.' )
		).toBeInTheDocument();
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);
		expect(
			await within( dialog ).findByText(
				'Sources that use it: Night SFTP. Their fetches will fail until the credential is set again, and schedules that read them will pause.'
			)
		).toBeInTheDocument();
		// No API wording, and the sources are read again.
		expect( within( dialog ).queryByText( /send force/ ) ).toBeNull();
		expect( list.refresh ).toHaveBeenCalled();
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);
		await within( region ).findByText( 'Deleted the credential sftp-key.' );
		expect( writes.map( ( w ) => w.key ) ).toEqual( [
			'DELETE credentials/sftp-key',
			'DELETE credentials/sftp-key?force=true',
		] );
	} );

	it( 'has no axe violations with rows and in both dialogs', async () => {
		answer();
		const { container } = render(
			<SourcesTab list={ ready( [ FEED, FILES ] ) } />
		);
		await section();
		expect( await audit( container ) ).toHaveNoViolations();

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Replace the credential shop-key',
			} )
		);
		expect(
			await audit( screen.getByRole( 'dialog' ) )
		).toHaveNoViolations();
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a credential' } )
		);
		fireEvent.click(
			within( screen.getByRole( 'dialog' ) ).getByRole( 'radio', {
				name: 'Secret',
			} )
		);
		expect(
			await audit( screen.getByRole( 'dialog' ) )
		).toHaveNoViolations();
		fireEvent.click( screen.getByRole( 'button', { name: 'Cancel' } ) );

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Delete the credential shop-key',
			} )
		);
		expect(
			await audit( screen.getByRole( 'dialog' ) )
		).toHaveNoViolations();
	} );
} );

describe( 'OAuth credentials', () => {
	const OAUTH = {
		profiles: {
			'oauth2-client': [ 'generic', 'shopify' ],
			'oauth2-code': [ 'generic', 'google', 'shopify' ],
		},
		redirectUri:
			'https://cms.example.com/wp-admin/admin-post.php?action=flux_importer_oauth',
	};
	const SIGN_IN = {
		name: 'api',
		kind: 'oauth2-code',
		fields: {
			profile: 'generic',
			authorizeUrl: 'https://auth.example.com/authorize',
			tokenUrl: 'https://auth.example.com/token',
			clientId: 'test-client-not-real',
		},
		hasSecret: true,
		sources: 0,
	};
	const assign = jest.fn();
	let realLocation;

	beforeEach( () => {
		window.sessionStorage.clear();
		window.history.replaceState( null, '', '/wp-admin/admin.php' );
		realLocation = window.location;
		assign.mockReset();
	} );

	afterEach( () => {
		if ( window.location !== realLocation ) {
			Object.defineProperty( window, 'location', {
				configurable: true,
				value: realLocation,
			} );
		}
		window.history.replaceState( null, '', '/' );
	} );

	function withOAuth( items, over = {} ) {
		return answer( {
			'GET credentials': () =>
				Promise.resolve( {
					items,
					total: items.length,
					oauth: OAUTH,
				} ),
			...over,
		} );
	}

	it( 'Connect posts start, keeps the state and tab secret in sessionStorage, and navigates', async () => {
		const writes = withOAuth( [ SIGN_IN ], {
			'POST oauth/start': () =>
				Promise.resolve( {
					authorizeUrl:
						'https://auth.example.com/authorize?state=test-state-1',
					state: 'test-state-1',
					tabSecret: 'test-tab-secret-not-real',
				} ),
		} );
		Object.defineProperty( window, 'location', {
			configurable: true,
			value: { ...realLocation, assign },
		} );
		render( <SourcesTab list={ ready( [] ) } /> );
		const region = await screen.findByRole( 'region', {
			name: 'Credentials',
		} );
		const row = ( await within( region ).findByText( 'api' ) ).closest(
			'tr'
		);
		expect( row ).toHaveTextContent( 'OAuth sign-in (Generic)' );
		expect( row ).toHaveTextContent( 'Not connected yet' );

		fireEvent.click(
			within( row ).getByRole( 'button', { name: 'Connect api' } )
		);

		await waitFor( () => expect( assign ).toHaveBeenCalled() );
		expect( writes ).toEqual( [
			{ key: 'POST oauth/start', data: { credential: 'api' } },
		] );
		expect(
			JSON.parse(
				window.sessionStorage.getItem(
					'fluximporter.oauth.test-state-1'
				)
			)
		).toEqual( {
			state: 'test-state-1',
			tabSecret: 'test-tab-secret-not-real',
			credential: 'api',
		} );
		expect( assign ).toHaveBeenCalledWith(
			'https://auth.example.com/authorize?state=test-state-1'
		);
	} );

	it( 'the Sources tab completes a state it started and strips the query', async () => {
		window.sessionStorage.setItem(
			'fluximporter.oauth.test-state-2',
			JSON.stringify( {
				state: 'test-state-2',
				tabSecret: 'test-tab-secret-not-real',
				credential: 'api',
			} )
		);
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=flux-importer&tab=sources&oauth=complete&state=test-state-2'
		);
		const writes = withOAuth( [ SIGN_IN ], {
			'POST oauth/complete': () =>
				Promise.resolve( { result: 'connected' } ),
		} );

		render( <SourcesTab list={ ready( [] ) } /> );

		expect(
			await screen.findByText(
				'api: Connected. Sources that use this credential can fetch now.'
			)
		).toBeInTheDocument();
		expect( writes ).toEqual( [
			{
				key: 'POST oauth/complete',
				data: {
					state: 'test-state-2',
					tabSecret: 'test-tab-secret-not-real',
				},
			},
		] );
		expect(
			window.sessionStorage.getItem( 'fluximporter.oauth.test-state-2' )
		).toBeNull();
		expect( window.location.search ).toBe(
			'?page=flux-importer&tab=sources'
		);
	} );

	it( "the Sources tab ignores a state it didn't start", async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=flux-importer&tab=sources&oauth=complete&state=someone-elses'
		);
		withOAuth( [ SIGN_IN ] );

		render( <SourcesTab list={ ready( [] ) } /> );
		await section().catch( () => {} );
		await screen.findByRole( 'region', { name: 'Credentials' } );

		const posted = apiFetch.mock.calls.filter(
			( [ request ] ) => 'GET' !== ( request.method ?? 'GET' )
		);
		expect( posted ).toEqual( [] );
		expect( window.location.search ).toBe(
			'?page=flux-importer&tab=sources'
		);
	} );

	it( 'shows a failed callback in fixed words, never the provider text', async () => {
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=flux-importer&tab=sources&oauth=denied'
		);
		withOAuth( [ SIGN_IN ] );

		render( <SourcesTab list={ ready( [] ) } /> );

		expect(
			await screen.findByText(
				'The sign-in was refused at the provider.'
			)
		).toBeInTheDocument();
	} );

	it( 'adds a Google sign-in with its client ID and secret, and shows the redirect URL', async () => {
		const writes = withOAuth( [] );
		render( <SourcesTab list={ ready( [] ) } /> );
		const region = await screen.findByRole( 'region', {
			name: 'Credentials',
		} );
		await within( region ).findByText( 'No credentials yet' );
		fireEvent.click(
			within( region ).getByRole( 'button', { name: 'Add a credential' } )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Add a credential',
		} );
		fireEvent.change( within( dialog ).getByLabelText( /^Name/ ), {
			target: { value: 'sheets' },
		} );
		fireEvent.click( within( dialog ).getByLabelText( 'OAuth sign-in' ) );
		fireEvent.change( within( dialog ).getByLabelText( 'Provider' ), {
			target: { value: 'google' },
		} );
		expect( within( dialog ).getByText( OAUTH.redirectUri ) ).toBeVisible();
		const save = within( dialog ).getByRole( 'button', {
			name: 'Save credential',
		} );
		fireEvent.change(
			within( dialog ).getByLabelText( 'Client ID (required)' ),
			{ target: { value: 'test-google-client-not-real' } }
		);
		expect( save ).toBeDisabled();
		fireEvent.change( within( dialog ).getByLabelText( 'Client secret' ), {
			target: { value: 'test-google-secret-not-real' },
		} );
		fireEvent.click( save );

		await waitFor( () => expect( writes ).toHaveLength( 1 ) );
		expect( writes[ 0 ] ).toEqual( {
			key: 'PUT credentials/sheets',
			data: {
				kind: 'oauth2-code',
				fields: {
					profile: 'google',
					clientId: 'test-google-client-not-real',
				},
				clientSecret: 'test-google-secret-not-real',
			},
		} );
	} );

	const SHEETS = {
		name: 'sheets',
		kind: 'oauth2-code',
		fields: { profile: 'google', clientId: 'test-google-client-not-real' },
		hasSecret: true,
		connected: true,
		sources: 0,
	};

	async function confirmDelete( name ) {
		const region = await screen.findByRole( 'region', {
			name: 'Credentials',
		} );
		await within( region ).findByText( name );
		fireEvent.click(
			within( region ).getByRole( 'button', {
				name: `Delete the credential ${ name }`,
			} )
		);
		return {
			region,
			dialog: screen.getByRole( 'dialog', {
				name: `Delete the credential ${ name }`,
			} ),
		};
	}

	it( 'deleting a revoked sign-in says only that it was deleted', async () => {
		const writes = withOAuth( [ SHEETS ], {
			'DELETE credentials/sheets': () =>
				Promise.resolve( { deleted: true, revoke: 'revoked' } ),
		} );
		render( <SourcesTab list={ ready( [] ) } /> );
		const { region, dialog } = await confirmDelete( 'sheets' );
		expect(
			within( dialog ).queryByText( /without Pro/ )
		).not.toBeInTheDocument();

		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);

		await within( region ).findByText( 'Deleted the credential sheets.' );
		expect( writes ).toEqual( [
			{ key: 'DELETE credentials/sheets', data: undefined },
		] );
	} );

	it( 'a revoke that failed is named in the notice, and the delete went ahead', async () => {
		withOAuth( [ SHEETS ], {
			'DELETE credentials/sheets': () =>
				Promise.resolve( { deleted: true, revoke: 'failed' } ),
		} );
		render( <SourcesTab list={ ready( [] ) } /> );
		const { region, dialog } = await confirmDelete( 'sheets' );

		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);

		await within( region ).findByText(
			"Deleted the credential sheets. Google didn't confirm it revoked the sign-in. Remove its access in your Google account."
		);
	} );

	it( 'without Pro, the delete confirmation says the sign-in is not revoked', async () => {
		answer( {
			'GET credentials': () =>
				Promise.resolve( { items: [ SHEETS ], total: 1 } ),
			'DELETE credentials/sheets': () =>
				Promise.resolve( { deleted: true, revoke: 'unavailable' } ),
		} );
		render( <SourcesTab list={ ready( [] ) } /> );
		const { region, dialog } = await confirmDelete( 'sheets' );
		expect(
			within( dialog ).getByText(
				"Flux Importer can't revoke this sign-in without Pro. Remove its access in your Google account."
			)
		).toBeInTheDocument();

		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);

		await within( region ).findByText(
			"Deleted the credential sheets. Flux Importer couldn't revoke the sign-in. Remove its access in your Google account."
		);
	} );

	it( 'a sign-in with no revoke endpoint is never revoked, so both messages say to remove its access', async () => {
		const generic = { ...SIGN_IN, connected: true };
		const shop = {
			name: 'shop',
			kind: 'oauth2-code',
			fields: {
				profile: 'shopify',
				shop: 'flux-fixture.myshopify.com',
				clientId: 'test-shopify-client-not-real',
			},
			hasSecret: true,
			connected: true,
			sources: 0,
		};
		withOAuth( [ generic, shop ], {
			'DELETE credentials/api': () =>
				Promise.resolve( { deleted: true, revoke: 'unavailable' } ),
			'DELETE credentials/shop': () =>
				Promise.resolve( { deleted: true, revoke: 'unavailable' } ),
		} );
		render( <SourcesTab list={ ready( [] ) } /> );

		let { region, dialog } = await confirmDelete( 'api' );
		expect(
			within( dialog ).getByText(
				"Flux Importer can't revoke this sign-in. Remove its access in your auth.example.com account."
			)
		).toBeInTheDocument();
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);
		await within( region ).findByText(
			"Deleted the credential api. Flux Importer couldn't revoke the sign-in. Remove its access in your auth.example.com account."
		);

		( { region, dialog } = await confirmDelete( 'shop' ) );
		expect(
			within( dialog ).getByText(
				"Flux Importer can't revoke this sign-in. Uninstall the app from your Shopify store."
			)
		).toBeInTheDocument();
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete' } )
		);
		await within( region ).findByText(
			"Deleted the credential shop. Flux Importer couldn't revoke the sign-in. Uninstall the app from your Shopify store."
		);
	} );

	it( 'an identity edit that drops a generic grant says to remove its access, and a same-identity edit says nothing', async () => {
		let revoke = 'unavailable';
		const writes = withOAuth( [ { ...SIGN_IN, connected: true } ], {
			'PUT credentials/api': () =>
				Promise.resolve( {
					name: 'api',
					kind: 'oauth2-code',
					...( revoke ? { revoke } : {} ),
				} ),
		} );
		render( <SourcesTab list={ ready( [] ) } /> );
		const region = await screen.findByRole( 'region', {
			name: 'Credentials',
		} );
		await within( region ).findByText( 'api' );

		const edit = async ( clientId ) => {
			fireEvent.click(
				within( region ).getByRole( 'button', {
					name: 'Edit the credential api',
				} )
			);
			const dialog = screen.getByRole( 'dialog', {
				name: 'Edit the credential api',
			} );
			fireEvent.change(
				within( dialog ).getByLabelText( 'Client ID (required)' ),
				{ target: { value: clientId } }
			);
			// The save's answer and the list read it triggers settle inside act.
			await act( async () => {
				fireEvent.click(
					within( dialog ).getByRole( 'button', {
						name: 'Save credential',
					} )
				);
			} );
		};

		await edit( 'another-client-not-real' );
		const notice = await within( region ).findByText(
			"Saved the credential api. Flux Importer couldn't revoke the sign-in. Remove its access in your auth.example.com account."
		);
		// Shown on the page, not only announced to screen readers.
		expect( notice ).toBeVisible();
		expect( notice.closest( '.screen-reader-text' ) ).toBeNull();
		expect( writes[ 0 ].key ).toBe( 'PUT credentials/api' );

		revoke = null;
		await edit( 'test-client-not-real' );
		await within( region ).findByText( 'Saved the credential api.' );
	} );

	it( 'Disconnect shows the remove-access notice whenever the grant is not revoked', async () => {
		let revoke = 'revoked';
		const writes = withOAuth( [ SHEETS ], {
			'POST oauth/disconnect': () =>
				Promise.resolve( { disconnected: true, revoke } ),
		} );
		render( <SourcesTab list={ ready( [] ) } /> );
		const region = await screen.findByRole( 'region', {
			name: 'Credentials',
		} );
		await within( region ).findByText( 'sheets' );
		const disconnect = async () => {
			await act( async () => {
				fireEvent.click(
					within( region ).getByRole( 'button', {
						name: 'Disconnect sheets',
					} )
				);
			} );
		};

		await disconnect();
		const said = await within( region ).findByText(
			'Disconnected sheets.'
		);
		expect( said ).toBeVisible();
		expect( writes ).toEqual( [
			{ key: 'POST oauth/disconnect', data: { credential: 'sheets' } },
		] );

		revoke = 'failed';
		await disconnect();
		const notice = await within( region ).findByText(
			"Disconnected sheets. Google didn't confirm it revoked the sign-in. Remove its access in your Google account."
		);
		// Shown on the page, not only announced to screen readers.
		expect( notice ).toBeVisible();
		expect( notice.closest( '.screen-reader-text' ) ).toBeNull();

		revoke = 'unavailable';
		await disconnect();
		expect(
			await within( region ).findByText(
				"Disconnected sheets. Flux Importer couldn't revoke the sign-in. Remove its access in your Google account."
			)
		).toBeVisible();
	} );

	it( 'Disconnect of a sign-in with no revoke endpoint says to remove its access', async () => {
		withOAuth( [ { ...SIGN_IN, connected: true } ], {
			'POST oauth/disconnect': () =>
				Promise.resolve( {
					disconnected: true,
					revoke: 'unavailable',
				} ),
		} );
		render( <SourcesTab list={ ready( [] ) } /> );
		const region = await screen.findByRole( 'region', {
			name: 'Credentials',
		} );
		await within( region ).findByText( 'api' );

		await act( async () => {
			fireEvent.click(
				within( region ).getByRole( 'button', {
					name: 'Disconnect api',
				} )
			);
		} );

		expect(
			await within( region ).findByText(
				"Disconnected api. Flux Importer couldn't revoke the sign-in. Remove its access in your auth.example.com account."
			)
		).toBeVisible();
	} );

	it( 'a sign-in that was never connected has nothing to remove', async () => {
		withOAuth( [ SIGN_IN ] );
		render( <SourcesTab list={ ready( [] ) } /> );
		const { dialog } = await confirmDelete( 'api' );
		expect(
			within( dialog ).queryByText( /revoke/ )
		).not.toBeInTheDocument();
	} );

	it( 'offers no OAuth kind without Flux Importer Pro', async () => {
		answer();
		render( <SourcesTab list={ ready( [] ) } /> );
		const region = await section();
		fireEvent.click(
			within( region ).getByRole( 'button', { name: 'Add a credential' } )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Add a credential',
		} );
		expect(
			within( dialog ).queryByLabelText( 'OAuth sign-in' )
		).not.toBeInTheDocument();
	} );
} );
