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
import { SourcesTab } from '../SourcesTab.jsx';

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
} );
