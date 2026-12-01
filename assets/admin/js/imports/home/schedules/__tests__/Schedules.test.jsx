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
import { describeTiming, fromCron, toCron } from '../cron.js';
import { SchedulesTab } from '../SchedulesTab.jsx';

const TEMPLATE = { id: 't1', name: 'Products', revision: 3 };
const SOURCE = {
	id: 's1',
	name: 'Supplier feed',
	url: 'https://feeds.example.com/products.csv',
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

function row( fields = {} ) {
	return {
		id: 'a1',
		name: 'Nightly',
		templateId: 't1',
		templateRevision: 3,
		sourceId: 's1',
		cron: '0 6 * * *',
		publish: true,
		enabled: true,
		pause: null,
		due: null,
		current: null,
		lastLaunch: null,
		launchFailures: 0,
		nextRunAt: '2026-12-02T06:00:00.000Z',
		revision: 1,
		...fields,
	};
}

function renderTab(
	list,
	{ templates = [ TEMPLATE ], sources = [ SOURCE ] } = {}
) {
	const goTo = jest.fn();
	render(
		<SchedulesTab
			list={ list }
			templates={ ready( templates ) }
			sources={ ready( sources ) }
			goTo={ goTo }
		/>
	);
	return goTo;
}

beforeEach( () => {
	apiFetch.mockReset();
} );

describe( 'cron timings', () => {
	it( 'writes and reads the builder patterns, and anything else is custom', () => {
		expect( toCron( { kind: 'hourly', minute: 15 } ) ).toBe( '15 * * * *' );
		expect( toCron( { kind: 'daily', hour: 6, minute: 0 } ) ).toBe(
			'0 6 * * *'
		);
		expect(
			toCron( { kind: 'weekly', day: 1, hour: 18, minute: 30 } )
		).toBe( '30 18 * * 1' );
		expect( fromCron( '30 18 * * 1' ) ).toEqual( {
			kind: 'weekly',
			day: 1,
			hour: 18,
			minute: 30,
		} );
		expect( fromCron( '05 6 * * *' ) ).toEqual( {
			kind: 'custom',
			cron: '05 6 * * *',
		} );
		expect( fromCron( '@daily' ).kind ).toBe( 'custom' );
		expect( describeTiming( fromCron( '0 6 * * *' ) ) ).toBe(
			'Every day at 06:00 UTC'
		);
		expect( describeTiming( fromCron( '30 18 * * 0' ) ) ).toBe(
			'Every Sunday at 18:30 UTC'
		);
	} );
} );

describe( 'New schedule', () => {
	it( 'creates a weekly schedule with every field and reads the list again', async () => {
		apiFetch.mockImplementation( ( { method, data } ) =>
			'POST' === method
				? Promise.resolve( { schedule: row( { name: data.name } ) } )
				: Promise.reject( { code: 'rest_no_route' } )
		);
		const list = ready();
		renderTab( list );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'New schedule' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'New schedule',
		} );
		expect( dialog ).toHaveTextContent(
			'A schedule fetches a saved source and imports it with a saved template.'
		);
		expect( dialog ).toHaveTextContent(
			'Times are in UTC, as WordPress runs schedules.'
		);
		const form = within( dialog );
		fireEvent.change( form.getByLabelText( 'Name' ), {
			target: { value: 'Weekly products' },
		} );
		fireEvent.change( form.getByLabelText( 'Template' ), {
			target: { value: 't1' },
		} );
		fireEvent.change( form.getByLabelText( 'Source' ), {
			target: { value: 's1' },
		} );
		fireEvent.click( form.getByLabelText( 'Weekly' ) );
		fireEvent.change( form.getByLabelText( 'Day' ), {
			target: { value: '5' },
		} );
		fireEvent.change( form.getByLabelText( 'Time (UTC)' ), {
			target: { value: '18:30' },
		} );
		fireEvent.click( form.getByLabelText( 'Save them as drafts' ) );
		fireEvent.click(
			form.getByRole( 'button', { name: 'Create schedule' } )
		);

		await waitFor( () => expect( list.retry ).toHaveBeenCalled() );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/schedules',
			method: 'POST',
			data: {
				name: 'Weekly products',
				templateId: 't1',
				templateRevision: 3,
				sourceId: 's1',
				cron: '30 18 * * 5',
				publish: false,
			},
		} );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Created Weekly products.'
		);
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'says what is missing before anything is sent', async () => {
		renderTab( ready() );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'New schedule' } )
		);
		const form = within(
			await screen.findByRole( 'dialog', { name: 'New schedule' } )
		);
		fireEvent.click( form.getByLabelText( 'Custom' ) );
		fireEvent.click(
			form.getByRole( 'button', { name: 'Create schedule' } )
		);

		expect( await form.findByText( 'Enter a name.' ) ).toBeTruthy();
		expect( form.getByText( 'Choose a template.' ) ).toBeTruthy();
		expect( form.getByText( 'Choose a source.' ) ).toBeTruthy();
		expect( form.getByText( 'Enter a cron expression.' ) ).toBeTruthy();
		expect( apiFetch ).not.toHaveBeenCalled();
	} );

	it( "shows the server's cron problem under the expression", async () => {
		apiFetch.mockRejectedValue( {
			code: 'invalid_cron',
			message:
				'minute: "61" is not a value from 0 to 59, a range or a step.',
		} );
		renderTab( ready() );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'New schedule' } )
		);
		const form = within(
			await screen.findByRole( 'dialog', { name: 'New schedule' } )
		);
		fireEvent.change( form.getByLabelText( 'Name' ), {
			target: { value: 'Odd' },
		} );
		fireEvent.change( form.getByLabelText( 'Template' ), {
			target: { value: 't1' },
		} );
		fireEvent.change( form.getByLabelText( 'Source' ), {
			target: { value: 's1' },
		} );
		fireEvent.click( form.getByLabelText( 'Custom' ) );
		fireEvent.change( form.getByLabelText( 'Cron expression (UTC)' ), {
			target: { value: '61 * * * *' },
		} );
		fireEvent.click(
			form.getByRole( 'button', { name: 'Create schedule' } )
		);

		expect(
			await form.findByText(
				'minute: "61" is not a value from 0 to 59, a range or a step.'
			)
		).toBeTruthy();
	} );

	it( 'asks for a template and a source first, and goes to their tab', async () => {
		const goTo = renderTab( ready(), { sources: [] } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'New schedule' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'New schedule',
		} );
		expect( dialog ).toHaveTextContent(
			'Save a template and add a source first.'
		);
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Go to Sources' } )
		);
		expect( goTo ).toHaveBeenCalledWith( 'sources' );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );
} );

describe( 'The schedules table', () => {
	it( 'shows each schedule with its template, source, timing and last launch', () => {
		renderTab(
			ready( [
				row( {
					lastLaunch: {
						at: '2026-11-30T06:00:00.000Z',
						outcome: 'failed',
						errorCode: 'HTTP_ERROR',
					},
				} ),
				row( {
					id: 'a2',
					name: 'Hourly prices',
					cron: '15 * * * *',
					enabled: false,
					nextRunAt: null,
					pause: {
						reason: 'fetch_failed',
						message:
							'the feed could not be fetched several times in a row',
					},
				} ),
			] )
		);

		const rows = screen.getAllByRole( 'row' );
		expect( rows ).toHaveLength( 3 );
		expect( rows[ 1 ] ).toHaveTextContent( 'Nightly' );
		expect( rows[ 1 ] ).toHaveTextContent( 'Products' );
		expect( rows[ 1 ] ).toHaveTextContent( 'feeds.example.com' );
		expect( rows[ 1 ] ).toHaveTextContent( 'Every day at 06:00 UTC' );
		expect( rows[ 1 ] ).toHaveTextContent( 'Next:' );
		expect( rows[ 1 ] ).toHaveTextContent(
			"Couldn't start: The address answered with an error."
		);
		expect( rows[ 2 ] ).toHaveTextContent( 'Every hour at minute 15' );
		expect( rows[ 2 ] ).toHaveTextContent(
			'Paused Because the feed could not be fetched several times in a row.'
		);
		expect( rows[ 2 ] ).toHaveTextContent( 'Never launched' );
		expect(
			screen.getByRole( 'button', { name: 'Run now Hourly prices' } )
		).toBeDisabled();
		expect(
			screen.getByText( 'times in UTC', { exact: false } )
		).toBeTruthy();
	} );

	it( 'pauses with the revision read and queues a run', async () => {
		apiFetch.mockImplementation( ( { path, method } ) =>
			Promise.resolve(
				'PATCH' === method || path.endsWith( '/run' )
					? { schedule: row() }
					: {}
			)
		);
		const list = ready( [ row( { revision: 4 } ) ] );
		renderTab( list );

		fireEvent.click( screen.getByLabelText( 'Active: Nightly' ) );
		await waitFor( () =>
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				'Paused Nightly.'
			)
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/schedules/a1',
			method: 'PATCH',
			data: { revision: 4, enabled: false },
		} );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Run now Nightly' } )
		);
		await waitFor( () =>
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				'Queued a run of Nightly.'
			)
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/schedules/a1/run',
			method: 'POST',
		} );
		expect( list.retry ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'edits only what changed and offers Reload when the schedule changed elsewhere', async () => {
		apiFetch.mockImplementation( ( { method } ) =>
			'PATCH' === method
				? Promise.reject( {
						code: 'schedule_changed',
						message: 'changed',
				  } )
				: Promise.resolve( {
						schedule: row( { revision: 2, name: 'Nightly v2' } ),
				  } )
		);
		renderTab( ready( [ row() ] ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Edit' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Edit Nightly',
		} );
		const form = within( dialog );
		expect( form.getByLabelText( 'Daily' ) ).toBeChecked();
		expect( form.getByLabelText( 'Time (UTC)' ) ).toHaveValue( '06:00' );
		fireEvent.change( form.getByLabelText( 'Time (UTC)' ), {
			target: { value: '07:00' },
		} );
		fireEvent.click( form.getByRole( 'button', { name: 'Save changes' } ) );

		expect(
			await form.findByText( 'This schedule changed elsewhere.' )
		).toBeTruthy();
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/schedules/a1',
			method: 'PATCH',
			data: { revision: 1, cron: '0 7 * * *' },
		} );
		fireEvent.click( form.getByRole( 'button', { name: 'Reload' } ) );
		await waitFor( () =>
			expect( form.getByLabelText( 'Name' ) ).toHaveValue( 'Nightly v2' )
		);
	} );

	it( 'deletes a schedule only once asked, with its revision', async () => {
		apiFetch.mockResolvedValue( { deleted: true } );
		const list = ready( [ row( { revision: 5 } ) ] );
		renderTab( list );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Delete' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Delete Nightly?',
		} );
		expect( apiFetch ).not.toHaveBeenCalled();
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete schedule' } )
		);

		await waitFor( () =>
			expect( screen.getByRole( 'status' ) ).toHaveTextContent(
				'Deleted Nightly.'
			)
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/schedules/a1?revision=5',
			method: 'DELETE',
		} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );
} );
