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
import { draftedSchedulesText, SourcesTab } from '../SourcesTab.jsx';
import { FETCH_STEPS_MAX } from '../../../wizard/api.js';

const FORM = {
	label: 'Test files',
	notice: 'Test files are sent in clear text.',
	fields: [
		{ name: 'host', label: 'Host', type: 'text', required: true },
		{ name: 'port', label: 'Port', type: 'number', default: 2121 },
		{ name: 'password', label: 'Password', type: 'secret', required: true },
		{ name: 'path', label: 'Path', type: 'text', required: true },
		{ name: 'token', label: 'Token', type: 'secret' },
	],
};

const KINDS = {
	kinds: [
		{ kind: 'bare', label: 'bare', form: null },
		{ kind: 'test-files', label: 'Test files', form: FORM },
	],
};

const FILES = {
	id: 's2',
	name: 'Nightly files',
	kind: 'test-files',
	config: {
		host: 'files.example.com',
		port: 2121,
		path: '/exports/products.csv',
		credentials: { password: 'nightly-files-password' },
	},
	lastFetch: { at: '2026-12-01T06:00:00Z', bytes: 10 },
};

const GONE = {
	id: 's3',
	name: 'Old SFTP',
	kind: 'sftp',
	config: { host: 'sftp.example.com', path: 'out/a.csv' },
};

const URL_ROW = {
	id: 's1',
	name: 'Feed',
	url: 'https://user:secret@feeds.example.com/a.csv?key=k',
};

function ready( items = [] ) {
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
 * Answers the routes the tab and its dialog read, and records the writes.
 *
 * @param {Object} over Answers by `METHOD path-end`, each a function of the data.
 * @return {Object[]} The writes, in order.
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
			return Promise.resolve( KINDS );
		}
		if ( 'GET credentials' === key ) {
			return Promise.resolve( {
				items: [ { name: 'nightly-files-password', kind: 'secret' } ],
				total: 1,
			} );
		}
		if ( 'GET sources' === key ) {
			return Promise.resolve( { items: [ FILES ], total: 1 } );
		}
		if ( key.startsWith( 'PUT credentials/' ) ) {
			return Promise.resolve( { name: key.slice( 16 ), kind: 'secret' } );
		}
		if ( 'POST sources' === key ) {
			return Promise.resolve( { id: 'new', ...data } );
		}
		if ( key.startsWith( 'PATCH sources/' ) ) {
			return Promise.resolve( { ...FILES, ...data } );
		}
		return Promise.reject( { code: 'rest_no_route' } );
	} );
	return writes;
}

beforeEach( () => {
	apiFetch.mockReset();
} );

describe( 'Sources tab', () => {
	it( 'lists every kind with where it reads from, and a kind whose provider is gone', async () => {
		answer();
		render( <SourcesTab list={ ready( [ URL_ROW, FILES, GONE ] ) } /> );

		expect( screen.getByText( '3 sources' ) ).toBeInTheDocument();
		const rows = screen.getAllByRole( 'row' ).slice( 1 );
		// A URL's host and path only: never its userinfo or query.
		expect( rows[ 0 ] ).toHaveTextContent( 'feeds.example.com/a.csv' );
		expect( rows[ 0 ] ).not.toHaveTextContent( 'secret' );
		expect(
			await within( rows[ 1 ] ).findByText(
				'Test files · files.example.com · /exports/products.csv'
			)
		).toBeInTheDocument();
		expect(
			within( rows[ 2 ] ).getByText(
				'Unavailable: no active plugin reads “sftp” sources. Activate the plugin that added it to use this source.'
			)
		).toBeInTheDocument();
		expect(
			within( rows[ 2 ] ).getByRole( 'button', {
				name: 'Fetch Old SFTP now',
			} )
		).toBeDisabled();
		expect(
			within( rows[ 2 ] ).queryByRole( 'button', { name: /Edit/ } )
		).toBeNull();
		expect(
			within( rows[ 1 ] ).getByRole( 'button', {
				name: 'Edit Nightly files',
			} )
		).toBeInTheDocument();
	} );

	it( 'adds a source of a provider kind: the secret first, then the source naming it', async () => {
		const writes = answer( {
			'GET sources': () => Promise.resolve( { items: [], total: 0 } ),
			'GET credentials': () => Promise.resolve( { items: [], total: 0 } ),
		} );
		const list = ready();
		render( <SourcesTab list={ list } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a source' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Add a source',
		} );
		const kind = await within( dialog ).findByLabelText( 'Kind' );
		// URL, then the kinds with a form: a provider without one can't be added.
		expect(
			[ ...kind.querySelectorAll( 'option' ) ].map(
				( o ) => o.textContent
			)
		).toEqual( [ 'URL', 'Test files' ] );
		expect(
			within( dialog ).getByLabelText( 'Address' )
		).toBeInTheDocument();

		fireEvent.change( kind, { target: { value: 'test-files' } } );
		expect(
			within( dialog ).getByText( 'Test files are sent in clear text.' )
		).toBeInTheDocument();
		expect( within( dialog ).queryByLabelText( 'Address' ) ).toBeNull();
		const save = within( dialog ).getByRole( 'button', { name: 'Save' } );
		fireEvent.change( within( dialog ).getByLabelText( 'Name' ), {
			target: { value: 'Shop files' },
		} );
		fireEvent.change(
			within( dialog ).getByLabelText( 'Host (required)' ),
			{
				target: { value: 'files.example.com' },
			}
		);
		fireEvent.change(
			within( dialog ).getByLabelText( 'Path (required)' ),
			{
				target: { value: '/exports/*.csv' },
			}
		);
		expect( save ).toBeDisabled();
		fireEvent.change(
			within( dialog ).getByLabelText( 'Password (required)' ),
			{ target: { value: 'pa55' } }
		);
		expect( save ).toBeEnabled();
		fireEvent.click( save );

		await waitFor( () => expect( list.retry ).toHaveBeenCalledTimes( 1 ) );
		expect( writes ).toEqual( [
			{
				key: 'PUT credentials/shop-files-password',
				data: { kind: 'secret', value: 'pa55' },
			},
			{
				key: 'POST sources',
				data: {
					name: 'Shop files',
					kind: 'test-files',
					config: {
						host: 'files.example.com',
						port: 2121,
						path: '/exports/*.csv',
						credentials: { password: 'shop-files-password' },
					},
				},
			},
		] );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Saved Shop files.'
		);
	} );

	it( 'shows a refusal next to the field it names and deletes the secret it saved', async () => {
		const writes = answer( {
			'GET sources': () => Promise.resolve( { items: [], total: 0 } ),
			'GET credentials': () => Promise.resolve( { items: [], total: 0 } ),
			'POST sources': () =>
				Promise.reject( {
					code: 'BAD_CONFIG',
					message: 'The Test files "port" must be from 1 to 65535',
					data: { status: 400 },
				} ),
			'DELETE credentials/shop-files-password': () =>
				Promise.resolve( { deleted: true } ),
		} );
		render( <SourcesTab list={ ready() } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Add a source' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		fireEvent.change( await within( dialog ).findByLabelText( 'Kind' ), {
			target: { value: 'test-files' },
		} );
		for ( const [ label, value ] of [
			[ 'Name', 'Shop files' ],
			[ 'Host (required)', 'h' ],
			[ 'Port', '70000' ],
			[ 'Password (required)', 'pa55' ],
			[ 'Path (required)', 'a.csv' ],
		] ) {
			fireEvent.change( within( dialog ).getByLabelText( label ), {
				target: { value },
			} );
		}
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Save' } )
		);

		await waitFor( () =>
			expect( within( dialog ).getByLabelText( 'Port' ) ).toHaveAttribute(
				'aria-invalid',
				'true'
			)
		);
		expect(
			within( dialog ).getByText(
				'The Test files "port" must be from 1 to 65535'
			)
		).toBeInTheDocument();
		expect( writes.map( ( w ) => w.key ) ).toEqual( [
			'PUT credentials/shop-files-password',
			'POST sources',
			'DELETE credentials/shop-files-password',
		] );
	} );

	it( 'edits a provider source: its secret saved, only the changed config sent', async () => {
		const writes = answer();
		const list = ready( [ FILES ] );
		render( <SourcesTab list={ list } /> );

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Edit Nightly files' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Edit Nightly files',
		} );
		expect( within( dialog ).queryByLabelText( 'Kind' ) ).toBeNull();
		expect( within( dialog ).getByText( 'Saved' ) ).toBeInTheDocument();
		expect( dialog ).not.toHaveTextContent( 'nightly-files-password' );
		const save = within( dialog ).getByRole( 'button', { name: 'Save' } );
		expect( save ).toBeDisabled();

		fireEvent.change( within( dialog ).getByLabelText( 'Port' ), {
			target: { value: '21' },
		} );
		fireEvent.click( save );

		await waitFor( () => expect( list.retry ).toHaveBeenCalledTimes( 1 ) );
		expect( writes ).toEqual( [
			{
				key: 'PATCH sources/s2',
				data: {
					config: {
						host: 'files.example.com',
						port: 21,
						path: '/exports/products.csv',
						credentials: { password: 'nightly-files-password' },
					},
				},
			},
		] );
	} );

	it( 'says which schedules a change into a draft mode set to drafts, and reloads them (D72)', async () => {
		answer( {
			'PATCH sources/s2': ( data ) =>
				Promise.resolve( {
					...FILES,
					...data,
					draftedSchedules: [
						{ id: 'h1', name: 'Nightly', revision: 4 },
						{ id: 'h2', name: 'Weekly', revision: 2 },
					],
				} ),
		} );
		const schedules = ready( [] );
		render(
			<SourcesTab list={ ready( [ FILES ] ) } schedules={ schedules } />
		);

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Edit Nightly files' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		fireEvent.change( within( dialog ).getByLabelText( 'Port' ), {
			target: { value: '21' },
		} );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Save' } )
		);

		expect(
			await screen.findByText(
				'Saved Nightly files. 2 schedules of this source now save drafts. Turn Publish on in a schedule if you want drafts published.'
			)
		).toBeInTheDocument();
		expect( schedules.refresh ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'says as an alert a schedule the save couldn’t set to drafts (D72)', async () => {
		const STILL =
			'Schedule Nightly (h1) still publishes: turn Publish off in it, so it saves drafts';
		answer( {
			'PATCH sources/s2': ( data ) =>
				Promise.resolve( {
					...FILES,
					...data,
					draftedSchedules: [
						{ id: 'h2', name: 'Weekly', revision: 2 },
					],
					warnings: [ STILL ],
				} ),
		} );
		render(
			<SourcesTab list={ ready( [ FILES ] ) } schedules={ ready( [] ) } />
		);

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Edit Nightly files' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		fireEvent.change( within( dialog ).getByLabelText( 'Port' ), {
			target: { value: '21' },
		} );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Save' } )
		);

		const alert = await screen.findByRole( 'alert' );
		expect( alert ).toHaveTextContent(
			`Saved Nightly files. 1 schedule of this source now saves drafts. Turn Publish on in the schedule if you want drafts published. ${ STILL }`
		);
	} );

	it( 'counts one drafted schedule in the singular, and says nothing of none', () => {
		expect(
			draftedSchedulesText( [ { id: 'h1', name: 'Nightly' } ] )
		).toBe(
			'1 schedule of this source now saves drafts. Turn Publish on in the schedule if you want drafts published.'
		);
		expect( draftedSchedulesText( [] ) ).toBeNull();
		expect( draftedSchedulesText( undefined ) ).toBeNull();
	} );

	it( 'names the schedules a changed source pauses', async () => {
		answer();
		render(
			<SourcesTab
				list={ ready( [ FILES ] ) }
				schedules={ ready( [
					{
						id: 'h1',
						name: 'Nightly',
						sourceId: 's2',
						enabled: true,
					},
					{ id: 'h2', name: 'Off', sourceId: 's2', enabled: false },
				] ) }
			/>
		);

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Edit Nightly files' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		fireEvent.change( within( dialog ).getByLabelText( 'Name' ), {
			target: { value: 'Renamed' },
		} );
		expect( within( dialog ).queryByText( /pauses/ ) ).toBeNull();
		fireEvent.change( within( dialog ).getByLabelText( 'Port' ), {
			target: { value: '21' },
		} );

		expect(
			within( dialog ).getByText(
				'1 schedule reads this source: Nightly. Saving this change pauses it until you resume it on the Schedules tab.'
			)
		).toBeInTheDocument();
	} );

	it( 'sees no change in a source whose saved list is empty, so a rename pauses nothing (dialog-lists review I1)', async () => {
		const blogForm = {
			label: 'WordPress',
			fields: [
				{ name: 'site', label: 'Site', type: 'text' },
				{ name: 'statuses', label: 'Statuses', type: 'text' },
				{ name: 'meta', label: 'Meta keys', type: 'text' },
			],
		};
		const blog = {
			id: 's4',
			name: 'Blog',
			kind: 'wordpress',
			config: {
				mode: 'rest',
				site: 'https://blog.example',
				statuses: [ 'publish' ],
				meta: [],
			},
		};
		const writes = answer( {
			'GET sources/kinds': () =>
				Promise.resolve( {
					kinds: [
						{
							kind: 'wordpress',
							label: 'WordPress',
							form: blogForm,
						},
					],
				} ),
			'GET sources': () =>
				Promise.resolve( { items: [ blog ], total: 1 } ),
			'PATCH sources/s4': ( data ) =>
				Promise.resolve( { ...blog, ...data } ),
		} );
		const list = ready( [ blog ] );
		render(
			<SourcesTab
				list={ list }
				schedules={ ready( [
					{
						id: 'h1',
						name: 'Nightly',
						sourceId: 's4',
						enabled: true,
					},
				] ) }
			/>
		);

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Edit Blog' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Edit Blog',
		} );
		await waitFor( () =>
			expect(
				within( dialog ).getByLabelText( 'Meta keys' )
			).toHaveValue( '' )
		);
		const save = within( dialog ).getByRole( 'button', { name: 'Save' } );
		// Opened and untouched: nothing to save.
		expect( save ).toBeDisabled();
		fireEvent.change( within( dialog ).getByLabelText( 'Name' ), {
			target: { value: 'Blog renamed' },
		} );
		expect( within( dialog ).queryByText( /pauses/ ) ).toBeNull();
		fireEvent.click( save );

		await waitFor( () => expect( list.retry ).toHaveBeenCalledTimes( 1 ) );
		expect( writes ).toEqual( [
			{ key: 'PATCH sources/s4', data: { name: 'Blog renamed' } },
		] );
	} );

	it( 'pauses no schedule when a pinned key is forgotten', async () => {
		const pinnedForm = {
			...FORM,
			fields: [
				...FORM.fields,
				{
					name: 'hostKey',
					label: 'Host key',
					type: 'text',
					readOnly: true,
				},
			],
		};
		const pinned = {
			...FILES,
			config: { ...FILES.config, hostKey: 'SHA256:abc' },
			pinnedKeys: [ 'hostKey' ],
		};
		const writes = answer( {
			'GET sources/kinds': () =>
				Promise.resolve( {
					kinds: [
						{
							kind: 'test-files',
							label: 'Test files',
							form: pinnedForm,
						},
					],
				} ),
			'GET sources': () =>
				Promise.resolve( { items: [ pinned ], total: 1 } ),
		} );
		render(
			<SourcesTab
				list={ ready( [ pinned ] ) }
				schedules={ ready( [
					{
						id: 'h1',
						name: 'Nightly',
						sourceId: 's2',
						enabled: true,
					},
				] ) }
			/>
		);

		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Edit Nightly files' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		expect(
			within( dialog ).getByText( 'SHA256:abc' )
		).toBeInTheDocument();
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Forget Host key' } )
		);
		expect( within( dialog ).queryByText( /pauses/ ) ).toBeNull();
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Save' } )
		);

		await waitFor( () =>
			expect( writes ).toEqual( [
				{
					key: 'PATCH sources/s2',
					data: { config: FILES.config },
				},
			] )
		);
	} );

	it( 'fetches a source now, step by step, and says what came', async () => {
		let steps = 0;
		answer( {
			'POST sources/s2/fetch': () => {
				steps++;
				return Promise.resolve(
					steps < 3
						? { done: false, step: steps, bytes: steps * 10 }
						: { done: true, changed: true, bytes: 30 }
				);
			},
		} );
		const list = ready( [ FILES ] );
		render( <SourcesTab list={ list } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Fetch Nightly files now' } )
		);

		expect(
			await screen.findByText( 'Fetched Nightly files: new content.' )
		).toBeInTheDocument();
		expect( steps ).toBe( 3 );
		expect( list.refresh ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'says "No sources yet" without the Pro line once a provider adds kinds', async () => {
		answer();
		render( <SourcesTab list={ ready() } /> );

		expect(
			await screen.findByRole( 'heading', { name: 'No sources yet' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'link', { name: /Flux Importer Pro/ } )
		).toBeNull();
	} );

	it( 'keeps the URL empty state and the Pro line on a site with no other kinds', async () => {
		answer( {
			'GET sources/kinds': () => Promise.resolve( { kinds: [] } ),
		} );
		render( <SourcesTab list={ ready() } /> );

		expect(
			await screen.findByRole( 'link', { name: /Flux Importer Pro/ } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'heading', { name: 'No URL sources yet' } )
		).toBeInTheDocument();
	} );

	it( "deletes a removed secret's credential once the source is saved, unless another source names it", async () => {
		const withToken = {
			...FILES,
			config: {
				...FILES.config,
				credentials: {
					password: 'nightly-files-password',
					token: 'nightly-files-token',
				},
			},
		};
		const shared = {
			id: 's9',
			name: 'Other',
			kind: 'test-files',
			config: { credentials: { token: 'shared-token' } },
		};
		for ( const [ token, sources, deleted ] of [
			[ 'nightly-files-token', [ withToken ], true ],
			[ 'shared-token', [ withToken, shared ], false ],
		] ) {
			apiFetch.mockReset();
			const row = {
				...withToken,
				config: {
					...withToken.config,
					credentials: { ...withToken.config.credentials, token },
				},
			};
			const writes = answer( {
				'GET sources': () =>
					Promise.resolve( {
						items: sources.map( ( s ) =>
							s.id === row.id ? row : s
						),
						total: sources.length,
					} ),
				[ `DELETE credentials/${ token }` ]: () =>
					Promise.resolve( { deleted: true } ),
			} );
			const list = ready( [ row ] );
			const { unmount } = render( <SourcesTab list={ list } /> );

			fireEvent.click(
				await screen.findByRole( 'button', {
					name: 'Edit Nightly files',
				} )
			);
			const dialog = await screen.findByRole( 'dialog' );
			fireEvent.click(
				within( dialog ).getByRole( 'button', {
					name: 'Remove the saved Token',
				} )
			);
			fireEvent.click(
				within( dialog ).getByRole( 'button', { name: 'Save' } )
			);
			await waitFor( () => expect( list.retry ).toHaveBeenCalled() );

			expect( writes.map( ( w ) => w.key ) ).toEqual( [
				'PATCH sources/s2',
				...( deleted ? [ `DELETE credentials/${ token }` ] : [] ),
			] );
			expect( writes[ 0 ].data.config.credentials ).toEqual( {
				password: 'nightly-files-password',
			} );
			unmount();
		}
	} );

	it( 'stops Fetch now when the server never says done', async () => {
		let steps = 0;
		answer( {
			'POST sources/s2/fetch': () => {
				steps++;
				return Promise.resolve( {
					done: false,
					step: steps,
					bytes: 0,
				} );
			},
		} );
		render( <SourcesTab list={ ready( [ FILES ] ) } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Fetch Nightly files now' } )
		);

		expect(
			await screen.findByText(
				'Nightly files could not be fetched: The fetch did not finish. Try again.',
				{},
				{ timeout: 10000 }
			)
		).toBeInTheDocument();
		expect( steps ).toBe( FETCH_STEPS_MAX );
	} );
} );

const RELAY = {
	id: 'test-relay',
	label: 'SQL Server (through Test Relay)',
	endpoint: 'test-plugin/v1/relay/setup',
	form: {
		label: 'SQL Server (through Test Relay)',
		fields: [
			{
				name: 'address',
				label: 'Relay address',
				type: 'text',
				required: true,
			},
			{
				name: 'connection',
				label: 'Connection name',
				type: 'text',
				required: true,
			},
			{ name: 'token', label: 'Token', type: 'secret', required: true },
		],
	},
};

const SETUP_KEY = 'POST /test-plugin/v1/relay/setup';

/**
 * Opens Add a source, picks the Relay setup and fills it in.
 *
 * @return {Promise<HTMLElement>} The dialog.
 */
async function fillRelay() {
	fireEvent.click( screen.getByRole( 'button', { name: 'Add a source' } ) );
	const dialog = await screen.findByRole( 'dialog' );
	fireEvent.change( await within( dialog ).findByLabelText( 'Kind' ), {
		target: { value: 'setup:test-relay' },
	} );
	for ( const [ label, value ] of [
		[ 'Name', 'Products' ],
		[ 'Relay address (required)', ' https://relay.example.com ' ],
		[ 'Connection name (required)', 'products' ],
		[ 'Token (required)', 'not-a-real-token' ],
	] ) {
		fireEvent.change( within( dialog ).getByLabelText( label ), {
			target: { value },
		} );
	}
	return dialog;
}

describe( 'Source setups', () => {
	it( 'lists the setups after the kinds and posts the name and values to the setup', async () => {
		const writes = answer( {
			'GET sources/kinds': () =>
				Promise.resolve( { ...KINDS, setups: [ RELAY ] } ),
			[ SETUP_KEY ]: ( data ) =>
				Promise.resolve( {
					source: { id: 'r1', name: data.name, url: 'x' },
					message: 'Flux Relay 1.0.0 answered.',
				} ),
		} );
		const list = ready();
		render( <SourcesTab list={ list } /> );

		const filled = await fillRelay();
		expect(
			[
				...within( filled )
					.getByLabelText( 'Kind' )
					.querySelectorAll( 'option' ),
			].map( ( o ) => o.textContent )
		).toEqual( [ 'URL', 'Test files', 'SQL Server (through Test Relay)' ] );
		fireEvent.click(
			within( filled ).getByRole( 'button', { name: 'Save' } )
		);

		await waitFor( () => expect( list.retry ).toHaveBeenCalledTimes( 1 ) );
		// The setup saves the source and its credential itself: the dialog writes nothing else.
		expect( writes ).toEqual( [
			{
				key: SETUP_KEY,
				data: {
					name: 'Products',
					values: {
						address: 'https://relay.example.com',
						connection: 'products',
						token: 'not-a-real-token',
					},
				},
			},
		] );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Saved Products. Flux Relay 1.0.0 answered.'
		);
	} );

	it( "shows the setup's error code and message, next to the field it names", async () => {
		let refusal = {
			code: 'UNAUTHORIZED',
			message: 'Flux Relay refused the "token"',
		};
		const writes = answer( {
			'GET sources/kinds': () =>
				Promise.resolve( { kinds: [], setups: [ RELAY ] } ),
			[ SETUP_KEY ]: () => Promise.reject( refusal ),
		} );
		render( <SourcesTab list={ ready() } /> );

		const dialog = await fillRelay();
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Save' } )
		);
		// Beside the field it names, as that field's help.
		expect(
			await within( dialog ).findByText(
				'Flux Relay refused the "token" (UNAUTHORIZED)'
			)
		).toHaveAttribute(
			'id',
			within( dialog )
				.getByLabelText( 'Token (required)' )
				.getAttribute( 'aria-describedby' )
		);

		const scrolled = jest.fn();
		window.HTMLFormElement.prototype.scrollIntoView = scrolled;
		refusal = {
			code: 'LICENCE_INACTIVE',
			message: "Flux Relay's licence is inactive; its log says why",
		};
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Save' } )
		);
		expect(
			await within( dialog ).findByText(
				"Flux Relay's licence is inactive; its log says why (LICENCE_INACTIVE)"
			)
		).toBeInTheDocument();
		// A refusal above the fields brings the form's top into view.
		expect( scrolled ).toHaveBeenCalledWith( { block: 'start' } );
		delete window.HTMLFormElement.prototype.scrollIntoView;
		expect( writes.map( ( w ) => w.key ) ).toEqual( [
			SETUP_KEY,
			SETUP_KEY,
		] );
	} );

	it( 'shows the code a server named for a failed fetch', async () => {
		answer();
		render(
			<SourcesTab
				list={ ready( [
					{
						...URL_ROW,
						lastError: {
							at: '2026-12-08T10:00:00Z',
							code: 'HTTP_ERROR',
							remote: { code: 'NOT_STAGED', message: 'Not yet' },
						},
					},
				] ) }
			/>
		);

		expect( await screen.findByText( 'NOT_STAGED' ) ).toBeInTheDocument();
		expect( screen.queryByText( 'HTTP_ERROR' ) ).toBeNull();
	} );
} );
