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
import { useList } from '../../useList.js';
import { listSchedules } from '../api.js';
import { describeTiming, fromCron, launchMessage, toCron } from '../cron.js';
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
		refresh: jest.fn(),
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

describe( 'Last launch words', () => {
	it( 'says why a run a webhook queued did not start once the schedule imports users', () => {
		expect(
			launchMessage( {
				outcome: 'failed',
				errorCode: 'TRIGGER_USERS_REFUSED',
			} )
		).toBe(
			"Couldn't start: A webhook queued this run, and the schedule now imports users. A webhook can't start a user import: use Run now."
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

		await waitFor( () => expect( list.refresh ).toHaveBeenCalled() );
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
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'New schedule' } )
			).toHaveFocus()
		);
	} );
} );

describe( 'Entries missing from the feed', () => {
	const RULED = {
		id: 't2',
		name: 'Shop',
		revision: 2,
		missing: { action: 'trash', maxPercent: 20 },
	};

	async function openNew() {
		fireEvent.click(
			screen.getByRole( 'button', { name: 'New schedule' } )
		);
		const form = within(
			await screen.findByRole( 'dialog', { name: 'New schedule' } )
		);
		fireEvent.change( form.getByLabelText( 'Name' ), {
			target: { value: 'Shop nightly' },
		} );
		fireEvent.change( form.getByLabelText( 'Source' ), {
			target: { value: 's1' },
		} );
		return form;
	}

	it( 'asks only for a template that removes missing entries, and sends a lower threshold', async () => {
		apiFetch.mockResolvedValue( {
			schedule: row( { name: 'Shop nightly' } ),
		} );
		const list = ready();
		renderTab( list, { templates: [ TEMPLATE, RULED ] } );
		const form = await openNew();

		fireEvent.change( form.getByLabelText( 'Template' ), {
			target: { value: 't1' },
		} );
		expect(
			form.queryByLabelText( 'Entries missing from the feed' )
		).toBeNull();

		fireEvent.change( form.getByLabelText( 'Template' ), {
			target: { value: 't2' },
		} );
		const select = form.getByLabelText( 'Entries missing from the feed' );
		expect( select ).toHaveValue( 'template' );
		expect(
			Array.from( select.options ).map( ( o ) => o.textContent )
		).toEqual( [ 'As the template sets', 'Off', 'A lower threshold' ] );
		fireEvent.change( select, { target: { value: 'lower' } } );
		const percent = form.getByLabelText(
			'Stop when more than this percent is missing'
		);
		expect(
			form.getByText( "At most 20, the template's own threshold." )
		).toBeTruthy();

		fireEvent.change( percent, { target: { value: '21' } } );
		fireEvent.click(
			form.getByRole( 'button', { name: 'Create schedule' } )
		);
		expect(
			await form.findByText( 'Enter a whole number from 0 to 20.' )
		).toBeTruthy();
		expect( apiFetch ).not.toHaveBeenCalled();

		fireEvent.change( percent, { target: { value: '10' } } );
		fireEvent.click(
			form.getByRole( 'button', { name: 'Create schedule' } )
		);
		await waitFor( () => expect( list.refresh ).toHaveBeenCalled() );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/schedules',
			method: 'POST',
			data: expect.objectContaining( {
				templateId: 't2',
				missing: { maxPercent: 10 },
			} ),
		} );
	} );

	it( 'sends "template" on create unless another choice is made', async () => {
		apiFetch.mockResolvedValue( { schedule: row() } );
		renderTab( ready(), { templates: [ TEMPLATE, RULED ] } );
		const form = await openNew();
		fireEvent.change( form.getByLabelText( 'Template' ), {
			target: { value: 't2' },
		} );
		fireEvent.click(
			form.getByRole( 'button', { name: 'Create schedule' } )
		);
		await waitFor( () => expect( apiFetch ).toHaveBeenCalled() );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data.missing ).toBe( 'template' );
	} );

	it( 'reads the stored choice on edit, and a rename alone sends none', async () => {
		apiFetch.mockResolvedValue( { schedule: row() } );
		const shop = row( {
			templateId: 't2',
			templateRevision: 2,
			missing: false,
		} );
		renderTab( ready( [ shop ] ), { templates: [ TEMPLATE, RULED ] } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Edit' } )
		);
		const form = within(
			await screen.findByRole( 'dialog', { name: 'Edit Nightly' } )
		);
		const select = form.getByLabelText( 'Entries missing from the feed' );
		expect( select ).toHaveValue( 'off' );

		// A rename alone sends no missing.
		fireEvent.change( form.getByLabelText( 'Name' ), {
			target: { value: 'Shop' },
		} );
		fireEvent.click( form.getByRole( 'button', { name: 'Save changes' } ) );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 1 ) );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			revision: 1,
			name: 'Shop',
		} );
	} );

	it( 'drops the setting when the template changes to one without the rule', async () => {
		apiFetch.mockResolvedValue( { schedule: row() } );
		const shop = row( {
			templateId: 't2',
			templateRevision: 2,
			missing: { maxPercent: 5 },
		} );
		renderTab( ready( [ shop ] ), { templates: [ TEMPLATE, RULED ] } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Edit' } )
		);
		const form = within(
			await screen.findByRole( 'dialog', { name: 'Edit Nightly' } )
		);
		expect(
			form.getByLabelText( 'Entries missing from the feed' )
		).toHaveValue( 'lower' );
		expect(
			form.getByLabelText( 'Stop when more than this percent is missing' )
		).toHaveValue( 5 );
		fireEvent.change( form.getByLabelText( 'Template' ), {
			target: { value: 't1' },
		} );
		fireEvent.click( form.getByRole( 'button', { name: 'Save changes' } ) );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 1 ) );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			revision: 1,
			templateId: 't1',
			templateRevision: 3,
			missing: null,
		} );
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
		expect( list.refresh ).toHaveBeenCalledTimes( 2 );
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

/**
 * The tab over the real `useList`, as Home gives it: the schedules are read through apiFetch.
 *
 * @param {Object} props
 * @param {Object} props.templates The templates, ready.
 * @return {JSX.Element} The tab.
 */
function LiveTab( { templates = ready( [ TEMPLATE ] ) } ) {
	const list = useList( listSchedules );
	return (
		<SchedulesTab
			list={ list }
			templates={ templates }
			sources={ ready( [ SOURCE ] ) }
		/>
	);
}

/**
 * Answers the schedules list with `rows()` and each write with `write( request )`.
 *
 * @param {Function} rows  The rows the list reads now.
 * @param {Function} write What a PATCH, POST or DELETE answers.
 */
function serve( rows, write ) {
	apiFetch.mockImplementation( ( request ) => {
		if ( ! request.method && request.path.endsWith( '/schedules' ) ) {
			return Promise.resolve( {
				items: rows(),
				hasMore: false,
				total: rows().length,
			} );
		}
		return write( request );
	} );
}

describe( 'After review', () => {
	it( 'keeps the table and focus while the list reads again after a toggle', async () => {
		let enabled = true;
		serve(
			() => [
				row( { enabled, nextRunAt: enabled ? row().nextRunAt : null } ),
			],
			() => {
				enabled = false;
				return Promise.resolve( { schedule: row( { enabled } ) } );
			}
		);
		render( <LiveTab /> );
		const toggle = await screen.findByLabelText( 'Active: Nightly' );
		toggle.focus();
		const skeletons = [];
		const watch = new window.MutationObserver( () => {
			if ( screen.queryByLabelText( 'Loading schedules' ) ) {
				skeletons.push( true );
			}
		} );
		watch.observe( document.body, { childList: true, subtree: true } );

		fireEvent.click( toggle );
		await screen.findByText( 'Paused Nightly.' );
		await waitFor( () =>
			expect(
				screen.getByLabelText( 'Active: Nightly' )
			).not.toBeChecked()
		);
		watch.disconnect();

		expect( skeletons ).toEqual( [] );
		expect( screen.getByLabelText( 'Active: Nightly' ) ).toBe( toggle );
		expect( toggle ).toHaveFocus();
	} );

	it( 'marks invalid fields, moves focus to the first and announces the errors', async () => {
		renderTab( ready() );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'New schedule' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'New schedule',
		} );
		const form = within( dialog );
		fireEvent.click(
			form.getByRole( 'button', { name: 'Create schedule' } )
		);

		const name = form.getByLabelText( 'Name' );
		await waitFor( () => expect( name ).toHaveFocus() );
		expect( name ).toHaveAttribute( 'aria-invalid', 'true' );
		expect( name ).toHaveAccessibleDescription( 'Enter a name.' );
		expect( form.getByLabelText( 'Template' ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		expect( form.getByLabelText( 'Template' ) ).toHaveAccessibleDescription(
			'Choose a template.'
		);
		expect( form.getByRole( 'alert' ) ).toHaveTextContent(
			'3 fields need attention.'
		);

		// An edited field drops its error; the others keep theirs.
		fireEvent.change( name, { target: { value: 'Nightly' } } );
		expect( name ).not.toHaveAttribute( 'aria-invalid' );
		expect( form.queryByText( 'Enter a name.' ) ).toBeNull();
		expect( form.getByText( 'Choose a template.' ) ).toBeTruthy();
	} );

	it( 'says when it runs under the time field', async () => {
		renderTab( ready() );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'New schedule' } )
		);
		const form = within(
			await screen.findByRole( 'dialog', { name: 'New schedule' } )
		);
		expect(
			form.getByLabelText( 'Time (UTC)' )
		).toHaveAccessibleDescription( 'Runs every day at 06:00 UTC.' );
		fireEvent.click( form.getByLabelText( 'Weekly' ) );
		fireEvent.change( form.getByLabelText( 'Day' ), {
			target: { value: '5' },
		} );
		fireEvent.change( form.getByLabelText( 'Time (UTC)' ), {
			target: { value: '18:30' },
		} );
		expect(
			form.getByLabelText( 'Time (UTC)' )
		).toHaveAccessibleDescription( 'Runs every Friday at 18:30 UTC.' );
		fireEvent.click( form.getByLabelText( 'Hourly' ) );
		expect(
			form.getByLabelText( 'Minute past the hour' )
		).toHaveAccessibleDescription( 'Runs every hour at minute 0.' );
	} );

	it( 'flags a schedule on an older template version and moves it to the current one', async () => {
		apiFetch.mockResolvedValue( {
			schedule: row( { templateRevision: 4, revision: 2 } ),
		} );
		const list = ready( [
			row( { templateRevision: 3 } ),
			row( {
				id: 'a2',
				name: 'Paused one',
				enabled: false,
				nextRunAt: null,
				templateRevision: 3,
			} ),
		] );
		renderTab( list, {
			templates: [ { ...TEMPLATE, revision: 4 } ],
		} );

		const rows = screen.getAllByRole( 'row' );
		expect( rows[ 1 ] ).toHaveTextContent(
			'Will pause at its next run: its template changed.'
		);
		expect( rows[ 2 ] ).toHaveTextContent(
			"Switched on, it runs the template's current version."
		);
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Use the current version for Nightly',
			} )
		);
		await screen.findByText(
			"Updated Nightly to its template's current version."
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/schedules/a1',
			method: 'PATCH',
			data: { revision: 1, templateId: 't1', templateRevision: 4 },
		} );
		expect( list.refresh ).toHaveBeenCalled();
	} );

	it( 'edit sends the current template revision of an outdated schedule', async () => {
		apiFetch.mockResolvedValue( {
			schedule: row( { templateRevision: 4 } ),
		} );
		renderTab( ready( [ row( { templateRevision: 3 } ) ] ), {
			templates: [ { ...TEMPLATE, revision: 4 } ],
		} );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Edit' } )
		);
		const form = within(
			await screen.findByRole( 'dialog', { name: 'Edit Nightly' } )
		);
		fireEvent.change( form.getByLabelText( 'Name' ), {
			target: { value: 'Nightly v2' },
		} );
		fireEvent.click( form.getByRole( 'button', { name: 'Save changes' } ) );

		await screen.findByText( 'Saved Nightly.' );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/schedules/a1',
			method: 'PATCH',
			data: {
				revision: 1,
				name: 'Nightly v2',
				templateId: 't1',
				templateRevision: 4,
			},
		} );
	} );

	it( 'a failed action reads the list again and says why in words', async () => {
		apiFetch.mockRejectedValue( {
			code: 'schedule_changed',
			message:
				'Schedule Nightly changed elsewhere (it is at revision 2); read it again',
		} );
		const list = ready( [ row() ] );
		renderTab( list );

		fireEvent.click( screen.getByLabelText( 'Active: Nightly' ) );

		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'Nightly changed elsewhere. The list was read again; try again.'
		);
		expect( list.refresh ).toHaveBeenCalled();
	} );

	it( 'keeps the delete confirm open with the error when the delete fails', async () => {
		apiFetch.mockRejectedValue( {
			code: 'schedule_busy',
			message:
				'Schedule Nightly is running a launch (job 4); wait for it to finish',
		} );
		const list = ready( [ row() ] );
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
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete schedule' } )
		);

		expect(
			await within( dialog ).findByRole( 'alert' )
		).toHaveTextContent(
			'Nightly is running a launch; try again when it ends.'
		);
		expect(
			screen.getByRole( 'dialog', { name: 'Delete Nightly?' } )
		).toBeTruthy();
		expect( list.refresh ).toHaveBeenCalled();
	} );

	it( 'retries a delete refused as changed elsewhere with the revision read again', async () => {
		let revision = 1;
		let deleted = false;
		serve(
			() => ( deleted ? [] : [ row( { revision } ) ] ),
			( { path, method } ) => {
				if ( 'DELETE' !== method ) {
					return Promise.reject( { code: 'unexpected' } );
				}
				if ( ! path.endsWith( `?revision=${ revision }` ) ) {
					return Promise.reject( { code: 'unexpected' } );
				}
				if ( 1 === revision ) {
					// Another admin edits it first.
					revision = 2;
					return Promise.reject( {
						code: 'schedule_changed',
						message: 'changed',
					} );
				}
				deleted = true;
				return Promise.resolve( { deleted: true } );
			}
		);
		render( <LiveTab /> );
		fireEvent.click(
			await screen.findByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Delete' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Delete Nightly?',
		} );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete schedule' } )
		);
		await within( dialog ).findByText(
			'Nightly changed elsewhere. The list was read again; try again.'
		);
		// The list has read revision 2.
		await waitFor( () =>
			expect(
				apiFetch.mock.calls.filter( ( [ r ] ) => ! r.method )
			).toHaveLength( 2 )
		);

		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete schedule' } )
		);

		await screen.findByText( 'Deleted Nightly.' );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/schedules/a1?revision=2',
			method: 'DELETE',
		} );
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
	} );

	it( 'closes the delete confirm when the schedule is already gone', async () => {
		apiFetch.mockRejectedValue( {
			code: 'schedule_not_found',
			message: 'Schedule not found',
		} );
		renderTab( ready( [ row() ] ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Delete' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Delete Nightly?',
		} );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Delete schedule' } )
		);

		expect( await screen.findByRole( 'alert' ) ).toHaveTextContent(
			'Nightly was deleted elsewhere.'
		);
		expect( screen.queryByRole( 'dialog' ) ).toBeNull();
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'New schedule' } )
			).toHaveFocus()
		);
	} );
} );

describe( 'Fix round 1: missing entries', () => {
	const RULED = {
		...TEMPLATE,
		revision: 4,
		missing: { action: 'trash', maxPercent: 20 },
	};
	const ASK =
		'This template removes entries missing from the feed, so choose what this schedule does about them, then save.';
	const ASK_ON =
		'This template removes entries missing from the feed, so choose what this schedule does about them, then save and switch the schedule on.';

	it( 'shows the pause words for a refused missing phase and an empty feed', () => {
		renderTab(
			ready( [
				row( {
					enabled: false,
					nextRunAt: null,
					pause: {
						reason: 'missing_refused',
						message: 'too many entries were missing from the feed',
					},
				} ),
				row( {
					id: 'a2',
					name: 'Empty one',
					enabled: false,
					nextRunAt: null,
					pause: {
						reason: 'empty_feed',
						message: 'the feed was empty',
					},
				} ),
			] )
		);
		const rows = screen.getAllByRole( 'row' );
		expect( rows[ 1 ] ).toHaveTextContent(
			'Paused Because too many entries were missing from the feed.'
		);
		expect( rows[ 2 ] ).toHaveTextContent(
			'Paused Because the feed was empty.'
		);
	} );

	it( 'opens Edit on the missing setting when switching on needs one, and sends it', async () => {
		apiFetch
			.mockRejectedValueOnce( {
				code: 'missing_required',
				message:
					'The template removes missing entries (rules.missing); set missing to false, "template" or { maxPercent }',
			} )
			.mockResolvedValueOnce( {
				schedule: row( { templateRevision: 4, missing: 'template' } ),
			} );
		const list = ready( [
			row( { enabled: false, nextRunAt: null, templateRevision: 3 } ),
		] );
		renderTab( list, { templates: [ RULED ] } );

		fireEvent.click( screen.getByLabelText( 'Active: Nightly' ) );
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Edit Nightly',
		} );
		const select = within( dialog ).getByLabelText(
			'Entries missing from the feed'
		);
		await waitFor( () => expect( select ).toHaveFocus() );
		expect( select ).toHaveAttribute( 'aria-invalid', 'true' );
		expect( within( dialog ).getByText( ASK_ON ) ).toBeTruthy();
		expect( screen.queryByText( /rules\.missing/ ) ).toBeNull();

		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Save changes' } )
		);
		await screen.findByText( 'Saved Nightly.' );
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/flux-importer/v1/schedules/a1',
			method: 'PATCH',
			data: {
				revision: 1,
				templateId: 't1',
				templateRevision: 4,
				missing: 'template',
			},
		} );
	} );

	it( 'reads the templates again on missing_required, so a stale list shows the setting', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'missing_required',
			message: 'The template removes missing entries (rules.missing)',
		} );
		const list = ready( [
			row( { enabled: false, nextRunAt: null, templateRevision: 3 } ),
		] );
		// The tab read the template before it took up `rules.missing`.
		const stale = ready( [ TEMPLATE ] );
		const sources = ready( [ SOURCE ] );
		const { rerender } = render(
			<SchedulesTab
				list={ list }
				templates={ stale }
				sources={ sources }
			/>
		);

		fireEvent.click( screen.getByLabelText( 'Active: Nightly' ) );
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Edit Nightly',
		} );
		expect( stale.refresh ).toHaveBeenCalled();
		rerender(
			<SchedulesTab
				list={ list }
				templates={ ready( [ RULED ] ) }
				sources={ sources }
			/>
		);
		const select = await within( dialog ).findByLabelText(
			'Entries missing from the feed'
		);
		expect( select ).toHaveAttribute( 'aria-invalid', 'true' );
		expect( within( dialog ).getByText( ASK_ON ) ).toBeTruthy();
	} );

	it( 'says what to do in words when "Use the current version" needs a setting', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'missing_required',
			message: 'The template removes missing entries (rules.missing)',
		} );
		renderTab( ready( [ row( { templateRevision: 3 } ) ] ), {
			templates: [ RULED ],
		} );
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Use the current version for Nightly',
			} )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Edit Nightly',
		} );
		await waitFor( () =>
			expect(
				within( dialog ).getByLabelText(
					'Entries missing from the feed'
				)
			).toHaveFocus()
		);
		expect( within( dialog ).getByText( ASK ) ).toBeTruthy();
	} );

	it( "maps a save refused over the template's threshold to the percent field", async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'invalid_options',
			message:
				"missing.maxPercent 15 is over the template's 10; a schedule can lower the threshold, never raise it",
		} );
		const templates = ready( [ RULED ] );
		render(
			<SchedulesTab
				list={ ready( [
					row( { templateRevision: 4, missing: 'template' } ),
				] ) }
				templates={ templates }
				sources={ ready( [ SOURCE ] ) }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Edit' } )
		);
		const form = within(
			await screen.findByRole( 'dialog', { name: 'Edit Nightly' } )
		);
		fireEvent.change(
			form.getByLabelText( 'Entries missing from the feed' ),
			{
				target: { value: 'lower' },
			}
		);
		const percent = form.getByLabelText(
			'Stop when more than this percent is missing'
		);
		fireEvent.change( percent, { target: { value: '15' } } );
		fireEvent.click( form.getByRole( 'button', { name: 'Save changes' } ) );

		expect(
			await form.findByText(
				"The template's threshold changed since this form opened. Enter a lower number."
			)
		).toBeTruthy();
		await waitFor( () => expect( percent ).toHaveFocus() );
		expect( screen.queryByText( /never raise it/ ) ).toBeNull();
		expect( templates.refresh ).toHaveBeenCalled();
	} );

	it( 'clears the percent error when the template changes', async () => {
		const OTHER = {
			id: 't3',
			name: 'Wide',
			revision: 1,
			missing: { action: 'trash', maxPercent: 50 },
		};
		renderTab( ready(), { templates: [ RULED, OTHER ] } );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'New schedule' } )
		);
		const form = within(
			await screen.findByRole( 'dialog', { name: 'New schedule' } )
		);
		fireEvent.change( form.getByLabelText( 'Template' ), {
			target: { value: 't1' },
		} );
		fireEvent.change(
			form.getByLabelText( 'Entries missing from the feed' ),
			{
				target: { value: 'lower' },
			}
		);
		fireEvent.change(
			form.getByLabelText(
				'Stop when more than this percent is missing'
			),
			{ target: { value: '30' } }
		);
		fireEvent.click(
			form.getByRole( 'button', { name: 'Create schedule' } )
		);
		expect(
			await form.findByText( 'Enter a whole number from 0 to 20.' )
		).toBeTruthy();

		fireEvent.change( form.getByLabelText( 'Template' ), {
			target: { value: 't3' },
		} );
		expect(
			form.queryByText( 'Enter a whole number from 0 to 20.' )
		).toBeNull();
	} );

	it( 'keeps the missing fields focusable while saving', async () => {
		apiFetch.mockReturnValue( new Promise( () => {} ) );
		renderTab(
			ready( [
				row( { templateRevision: 4, missing: { maxPercent: 5 } } ),
			] ),
			{
				templates: [ RULED ],
			}
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Edit' } )
		);
		const form = within(
			await screen.findByRole( 'dialog', { name: 'Edit Nightly' } )
		);
		const percent = form.getByLabelText(
			'Stop when more than this percent is missing'
		);
		fireEvent.change( percent, { target: { value: '6' } } );
		fireEvent.click( form.getByRole( 'button', { name: 'Save changes' } ) );
		await waitFor( () =>
			expect( percent ).toHaveAttribute( 'aria-disabled', 'true' )
		);
		expect( percent ).not.toBeDisabled();
		expect(
			form.getByLabelText( 'Entries missing from the feed' )
		).not.toBeDisabled();
	} );
} );

describe( 'Run log', () => {
	it( 'run log shows who was told', async () => {
		apiFetch.mockResolvedValue( {
			runs: [
				{
					jobId: 7,
					at: '2026-12-02T06:00:05.000Z',
					outcome: 'completed',
					counters: { created: 2, updated: 0, unchanged: 5 },
					notified: [
						{ to: 'ops@example.com', ok: true },
						{ to: 'owner@example.org', ok: true },
						{ to: 'bounce@example.net', ok: false },
					],
				},
				{
					jobId: 6,
					at: '2026-12-01T06:00:04.000Z',
					outcome: 'too_few_records',
					counters: {},
				},
			],
			alerts: [
				{
					kind: 'fetch_failed',
					to: 'ops@example.com',
					at: '2026-11-30T06:00:01.000Z',
					ok: true,
				},
				{
					kind: 'fetch_failed',
					to: 'owner@example.org',
					at: '2026-11-30T06:00:01.000Z',
					ok: false,
					error: 'The email could not be sent',
				},
			],
		} );
		renderTab( ready( [ row() ] ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Run log' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Nightly: run log',
		} );
		const log = within( dialog );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/schedules/a1/runs',
		} );
		expect(
			await log.findByText( 'Emailed ops@example.com, owner@example.org' )
		).toBeInTheDocument();
		expect(
			log.getByText( "Couldn't email bounce@example.net" )
		).toBeInTheDocument();
		expect(
			log.getByText( 'Stopped: the source had too few records' )
		).toBeInTheDocument();
		const open = log.getAllByRole( 'link', { name: /^Open the import/ } );
		expect( open[ 0 ] ).toHaveAttribute(
			'href',
			'admin.php?page=flux-importer&tab=jobs&job=7'
		);
		const alerts = log.getByRole( 'list', {
			name: "Alerts about runs that didn't start",
		} );
		expect(
			within( alerts ).getByText( /The feed couldn't be fetched/ )
		).toBeInTheDocument();
		expect(
			within( alerts ).getByText( 'Emailed ops@example.com' )
		).toBeInTheDocument();
		expect(
			within( alerts ).getByText( "Couldn't email owner@example.org" )
		).toBeInTheDocument();
	} );

	it( 'says how many runs it shows, newest first', async () => {
		const runs = Array.from( { length: 10 }, ( _, i ) => ( {
			jobId: 20 - i,
			at: `2026-12-${ String( 20 - i ).padStart(
				2,
				'0'
			) }T06:00:05.000Z`,
			outcome: 'completed',
			counters: { updated: 1 },
		} ) );
		apiFetch.mockResolvedValue( { runs, alerts: [] } );
		renderTab( ready( [ row() ] ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Run log' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Nightly: run log',
		} );
		expect(
			await within( dialog ).findByText(
				'Every day at 06:00 UTC · last 10 runs, newest first'
			)
		).toBeInTheDocument();
		const open = within( dialog ).getAllByRole( 'link', {
			name: /^Open the import/,
		} );
		expect( open ).toHaveLength( 10 );
		expect( open[ 0 ] ).toHaveAttribute(
			'href',
			'admin.php?page=flux-importer&tab=jobs&job=20'
		);
	} );

	it( 'says when a schedule has not run yet', async () => {
		apiFetch.mockResolvedValue( { runs: [], alerts: [] } );
		renderTab( ready( [ row() ] ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Actions for Nightly' } )
		);
		fireEvent.click(
			await screen.findByRole( 'menuitem', { name: 'Run log' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Nightly: run log',
		} );
		expect(
			await within( dialog ).findByText( 'No runs yet.' )
		).toBeInTheDocument();
		// Without runs, the sentence says only when it runs.
		expect(
			within( dialog ).getByText( 'Every day at 06:00 UTC' )
		).toBeInTheDocument();
	} );
} );
