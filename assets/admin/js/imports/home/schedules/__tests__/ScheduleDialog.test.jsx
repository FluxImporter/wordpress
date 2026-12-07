jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { ScheduleDialog } from '../ScheduleDialog.jsx';

const LABEL = 'Fail the run when the source has fewer than this many records';
const HINT =
	'Optional, from 1 to 1,000,000. Below it the run imports and removes nothing.';

const TEMPLATE = { id: 't1', name: 'Products', revision: 3 };
const SOURCE = { id: 's1', name: 'Supplier feed' };

function ready( items ) {
	return { status: 'ready', items, total: items.length, error: null };
}

function stored( fields = {} ) {
	return {
		id: 'a1',
		name: 'Nightly',
		templateId: 't1',
		templateRevision: 3,
		sourceId: 's1',
		cron: '0 6 * * *',
		publish: true,
		enabled: true,
		revision: 4,
		...fields,
	};
}

function open( schedule = null ) {
	const onSaved = jest.fn();
	const onClose = jest.fn();
	render(
		<ScheduleDialog
			schedule={ schedule }
			templates={ ready( [ TEMPLATE ] ) }
			sources={ ready( [ SOURCE ] ) }
			goTo={ jest.fn() }
			onClose={ onClose }
			onSaved={ onSaved }
		/>
	);
	return { onSaved, onClose };
}

function fillNew() {
	fireEvent.change( screen.getByLabelText( 'Name' ), {
		target: { value: 'Nightly' },
	} );
	fireEvent.change( screen.getByLabelText( 'Template' ), {
		target: { value: 't1' },
	} );
	fireEvent.change( screen.getByLabelText( 'Source' ), {
		target: { value: 's1' },
	} );
}

beforeEach( () => {
	apiFetch.mockReset();
	apiFetch.mockImplementation( ( { data } ) =>
		Promise.resolve( { schedule: stored( data ) } )
	);
} );

describe( 'ScheduleDialog', () => {
	it( 'sets Fail when fewer than N records', async () => {
		const { onSaved } = open();
		fillNew();
		const field = screen.getByLabelText( LABEL );
		expect( field ).toHaveValue( null );
		expect( screen.getByText( HINT ) ).toBeInTheDocument();
		fireEvent.change( field, { target: { value: '50' } } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Create schedule' } )
		);
		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toMatchObject( {
			name: 'Nightly',
			minRecords: 50,
		} );
	} );

	it( 'is empty by default, and an empty field sends nothing', async () => {
		const { onSaved } = open();
		fillNew();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Create schedule' } )
		);
		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).not.toHaveProperty(
			'minRecords'
		);
	} );

	it( 'refuses a number outside 1 to 1,000,000 before anything is sent', async () => {
		open();
		fillNew();
		const field = screen.getByLabelText( LABEL );
		for ( const value of [ '0', '1000001', '2.5', '-3' ] ) {
			fireEvent.change( field, { target: { value } } );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Create schedule' } )
			);
			expect(
				await screen.findByText(
					'Enter a whole number from 1 to 1,000,000.'
				)
			).toBeInTheDocument();
			expect( field ).toHaveAttribute( 'aria-invalid', 'true' );
		}
		expect( apiFetch ).not.toHaveBeenCalled();
		// Editing the field clears its error.
		fireEvent.change( field, { target: { value: '7' } } );
		expect(
			screen.queryByText( 'Enter a whole number from 1 to 1,000,000.' )
		).toBeNull();
	} );

	it( 'reads the stored minimum on edit, sends a change, and null when cleared', async () => {
		const first = open( stored( { minRecords: 50 } ) );
		const field = screen.getByLabelText( LABEL );
		expect( field ).toHaveValue( 50 );
		fireEvent.change( field, { target: { value: '10' } } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		await waitFor( () => expect( first.onSaved ).toHaveBeenCalled() );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			revision: 4,
			minRecords: 10,
		} );
	} );

	it( 'sends null when the stored minimum is cleared, and nothing when it is kept', async () => {
		const first = open( stored( { minRecords: 50 } ) );
		fireEvent.change( screen.getByLabelText( LABEL ), {
			target: { value: '' },
		} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		await waitFor( () => expect( first.onSaved ).toHaveBeenCalled() );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			revision: 4,
			minRecords: null,
		} );
	} );

	it( 'closes without a request when only the stored minimum is shown', async () => {
		const { onClose } = open( stored( { minRecords: 50 } ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		await waitFor( () => expect( onClose ).toHaveBeenCalled() );
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( 'edits recipients and the summary switch', async () => {
		// New: addresses separated by commas or spaces, with the summary chosen.
		const created = open();
		fillNew();
		const field = screen.getByLabelText( 'Email these addresses' );
		expect( field ).toHaveValue( '' );
		expect(
			screen.getByLabelText( 'Only when something went wrong' )
		).toBeChecked();
		fireEvent.change( field, {
			target: { value: 'ops@example.com,  Owner@example.org' },
		} );
		fireEvent.click( screen.getByLabelText( 'After every run' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Create schedule' } )
		);
		await waitFor( () => expect( created.onSaved ).toHaveBeenCalled() );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data.notify ).toEqual( {
			recipients: [ 'ops@example.com', 'Owner@example.org' ],
			summary: 'always',
		} );
	} );

	it( 'sends no notify setting on create without addresses', async () => {
		const { onSaved } = open();
		fillNew();
		fireEvent.click( screen.getByLabelText( 'Never' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Create schedule' } )
		);
		await waitFor( () => expect( onSaved ).toHaveBeenCalled() );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).not.toHaveProperty(
			'notify'
		);
	} );

	it( 'refuses too many addresses, a bad one and one listed twice before anything is sent', async () => {
		open();
		fillNew();
		const field = screen.getByLabelText( 'Email these addresses' );
		const tries = [
			[
				Array.from(
					{ length: 11 },
					( _, i ) => `a${ i }@example.com`
				).join( ', ' ),
				'Enter at most 10 addresses.',
			],
			[ 'ops@example.com, nope', 'nope is not an email address.' ],
			[
				'ops@example.com OPS@example.com',
				'OPS@example.com is listed twice.',
			],
		];
		for ( const [ value, error ] of tries ) {
			fireEvent.change( field, { target: { value } } );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Create schedule' } )
			);
			expect( await screen.findByText( error ) ).toBeInTheDocument();
			expect( field ).toHaveAttribute( 'aria-invalid', 'true' );
		}
		expect( apiFetch ).not.toHaveBeenCalled();
		fireEvent.change( field, { target: { value: 'ops@example.com' } } );
		expect(
			screen.queryByText( 'OPS@example.com is listed twice.' )
		).toBeNull();
	} );

	it( 'reads the stored setting on edit, sends a new summary, and null once the addresses go', async () => {
		const notify = {
			recipients: [ 'ops@example.com', 'owner@example.org' ],
			summary: 'problems',
		};
		const first = open( stored( { notify } ) );
		const field = screen.getByLabelText( 'Email these addresses' );
		expect( field ).toHaveValue( 'ops@example.com, owner@example.org' );
		expect(
			screen.getByLabelText( 'Only when something went wrong' )
		).toBeChecked();
		fireEvent.click( screen.getByLabelText( 'Never' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		await waitFor( () => expect( first.onSaved ).toHaveBeenCalled() );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			revision: 4,
			notify: { ...notify, summary: 'off' },
		} );
	} );

	it( 'sends null when every address is removed, and nothing when the setting is kept', async () => {
		const notify = { recipients: [ 'ops@example.com' ], summary: 'always' };
		const kept = open( stored( { notify } ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		await waitFor( () => expect( kept.onClose ).toHaveBeenCalled() );
		expect( apiFetch ).not.toHaveBeenCalled();
		fireEvent.change( screen.getByLabelText( 'Email these addresses' ), {
			target: { value: ' ' },
		} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Save changes' } )
		);
		await waitFor( () => expect( kept.onSaved ).toHaveBeenCalled() );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			revision: 4,
			notify: null,
		} );
	} );
} );
