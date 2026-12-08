jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import {
	act,
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { SourcesTab } from '../SourcesTab.jsx';

const CREDENTIALS = {
	items: [
		{ name: 'relay-token', kind: 'header', header: 'Authorization' },
		{ name: 'sftp-key', kind: 'secret' },
	],
	hasMore: false,
	total: 2,
};

function ready( items = [] ) {
	return {
		status: 'ready',
		items,
		total: items.length,
		error: null,
		retry: jest.fn(),
	};
}

/**
 * Answers the credentials list, and `create` for the sources POST.
 *
 * @param {Function} create What `POST sources` answers.
 */
function answer( create ) {
	apiFetch.mockImplementation( ( { path, method, data } ) => {
		if ( path.endsWith( '/credentials' ) ) {
			return Promise.resolve( CREDENTIALS );
		}
		if ( path.endsWith( '/sources' ) && 'POST' === method ) {
			return create( data );
		}
		return Promise.reject( { code: 'rest_no_route' } );
	} );
}

function fill( name, url ) {
	fireEvent.change( screen.getByLabelText( 'Name' ), {
		target: { value: name },
	} );
	fireEvent.change( screen.getByLabelText( 'Address' ), {
		target: { value: url },
	} );
}

beforeEach( () => {
	apiFetch.mockReset();
} );

describe( 'Add a source', () => {
	it( 'saves a URL source with a header credential and reads the list again', async () => {
		answer( ( data ) => Promise.resolve( { id: 'a1', ...data } ) );
		const list = ready();
		render( <SourcesTab list={ list } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a source' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Add a source',
		} );
		expect( dialog ).toHaveTextContent(
			'A source is where the site fetches its data from.'
		);
		const select = screen.getByLabelText( 'Credential' );
		await waitFor( () =>
			expect( select.querySelectorAll( 'option' ) ).toHaveLength( 2 )
		);
		expect(
			screen.getByRole( 'option', {
				name: 'relay-token (Authorization)',
			} )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'option', { name: /sftp-key/ } )
		).toBeNull();

		const save = screen.getByRole( 'button', { name: 'Save' } );
		expect( save ).toBeDisabled();
		fill( 'Products', ' https://relay.example.com/v1/sources/products ' );
		fireEvent.change( select, { target: { value: 'relay-token' } } );
		fireEvent.click( save );

		await waitFor( () => expect( list.retry ).toHaveBeenCalledTimes( 1 ) );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/sources',
			method: 'POST',
			data: {
				name: 'Products',
				url: 'https://relay.example.com/v1/sources/products',
				credential: 'relay-token',
			},
		} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Saved Products.'
		);
	} );

	it( 'keeps the saved line while the list reads again', async () => {
		answer( ( data ) => Promise.resolve( { id: 'a1', ...data } ) );
		const list = ready();
		const { rerender } = render( <SourcesTab list={ list } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a source' } )
		);
		await screen.findByRole( 'dialog' );
		fill( 'Products', 'https://example.com/a.csv' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );
		await waitFor( () => expect( list.retry ).toHaveBeenCalledTimes( 1 ) );

		rerender(
			<SourcesTab
				list={ {
					status: 'loading',
					items: [],
					total: 0,
					error: null,
					retry: list.retry,
				} }
			/>
		);
		expect( screen.getByRole( 'status', { name: '' } ) ).toHaveTextContent(
			'Saved Products.'
		);
		rerender(
			<SourcesTab list={ ready( [ { id: 'a1', name: 'Products' } ] ) } />
		);
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Saved Products.'
		);
		expect(
			screen.getByRole( 'button', { name: 'Add a source' } )
		).toBeInTheDocument();
	} );

	it( 'says a name is taken and keeps the dialog open', async () => {
		answer( () =>
			Promise.reject( {
				code: 'name_taken',
				message: 'A source named "Products" already exists',
				data: { status: 409 },
			} )
		);
		const list = ready();
		render( <SourcesTab list={ list } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a source' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		fill( 'Products', 'https://example.com/a.csv' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );

		expect(
			await within( dialog ).findByText(
				'A source with this name already exists.'
			)
		).toBeInTheDocument();
		expect( screen.getByRole( 'dialog' ) ).toBeInTheDocument();
		expect( list.retry ).not.toHaveBeenCalled();
	} );

	it( 'shows the server message for a refused address', async () => {
		answer( () =>
			Promise.reject( {
				code: 'URL_BLOCKED',
				message: 'The address 10.0.0.1 is not public',
				data: { status: 400 },
			} )
		);
		render( <SourcesTab list={ ready() } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a source' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		fill( 'Inside', 'http://10.0.0.1/feed' );
		fireEvent.click( screen.getByRole( 'button', { name: 'Save' } ) );

		expect(
			await within( dialog ).findByText(
				'The address 10.0.0.1 is not public'
			)
		).toBeInTheDocument();
	} );

	it( 'says when the credentials could not be loaded', async () => {
		apiFetch.mockImplementation( ( { path } ) =>
			path.endsWith( '/credentials' )
				? Promise.reject( {
						code: 'rest_forbidden',
						message: 'Sorry, you are not allowed to do that.',
						data: { status: 403 },
				  } )
				: Promise.reject( { code: 'rest_no_route' } )
		);
		render( <SourcesTab list={ ready() } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a source' } )
		);
		const dialog = await screen.findByRole( 'dialog' );

		expect(
			await within( dialog ).findByText(
				'The credentials could not be loaded, so none can be chosen: Sorry, you are not allowed to do that.'
			)
		).toBeInTheDocument();
		expect(
			screen.getByLabelText( 'Credential' ).querySelectorAll( 'option' )
		).toHaveLength( 1 );
	} );

	it( 'sends one request for two submits in the same tick', async () => {
		let settle;
		answer(
			( data ) =>
				new Promise( ( resolve ) => {
					settle = () => resolve( { id: 'a1', ...data } );
				} )
		);
		const list = ready();
		render( <SourcesTab list={ list } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a source' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		fill( 'Products', 'https://example.com/a.csv' );
		const form = dialog.querySelector( 'form' );
		act( () => {
			form.dispatchEvent(
				new Event( 'submit', { bubbles: true, cancelable: true } )
			);
			form.dispatchEvent(
				new Event( 'submit', { bubbles: true, cancelable: true } )
			);
		} );
		await act( async () => settle() );

		await waitFor( () => expect( list.retry ).toHaveBeenCalledTimes( 1 ) );
		const posts = apiFetch.mock.calls.filter(
			( [ request ] ) => 'POST' === request.method
		);
		expect( posts ).toHaveLength( 1 );
	} );

	it( 'is not offered while the list loads', async () => {
		answer( () => Promise.reject( {} ) );
		render(
			<SourcesTab
				list={ {
					status: 'loading',
					items: [],
					total: 0,
					error: null,
					retry: jest.fn(),
				} }
			/>
		);

		expect(
			screen.queryByRole( 'button', { name: 'Add a source' } )
		).toBeNull();
		// The kinds' answer arrives after the assertion.
		await act( async () => {} );
	} );
} );
