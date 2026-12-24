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
import { axe, toHaveNoViolations } from 'jest-axe';
import { JobsTab } from '../JobsTab.jsx';
import { logRows } from '../api.js';

expect.extend( toHaveNoViolations );

const NO_ROUTE = { code: 'rest_no_route', data: { status: 404 } };

function job( fields = {} ) {
	return {
		id: 1,
		kind: 'import',
		status: 'completed',
		dryRun: false,
		templateId: 't1',
		templateName: 'Products',
		origin: 'wizard',
		counters: { created: 2, updated: 1, unchanged: 0, failed: 0 },
		recordTotal: 3,
		read: 3,
		error: null,
		createdAt: '2026-12-01T10:00:00.000Z',
		updatedAt: '2026-12-01T10:00:00.000Z',
		startedAt: '2026-12-01T10:00:01.000Z',
		...fields,
	};
}

function ready( items, total = items.length ) {
	return {
		status: 'ready',
		items,
		total,
		error: null,
		retry: jest.fn(),
		refresh: jest.fn(),
	};
}

/**
 * Answers apiFetch by method and route: `routes['GET jobs?dryRun=1']`, `routes['POST jobs/5/run']`.
 * A function is called with the request; a missing route is the 404 of a route that doesn't exist.
 *
 * @param {Object} routes Answers by "METHOD route".
 * @return {Object[]} The requests made, in order.
 */
function answer( routes ) {
	const calls = [];
	apiFetch.mockImplementation( ( request ) => {
		const route = request.path.replace( /^\/flux-importer\/v1\//, '' );
		const key = `${ request.method ?? 'GET' } ${ route }`;
		calls.push( key );
		if ( ! ( key in routes ) ) {
			return Promise.reject( NO_ROUTE );
		}
		const value = routes[ key ];
		return 'function' === typeof value
			? value( request )
			: Promise.resolve( value );
	} );
	return calls;
}

beforeEach( () => {
	apiFetch.mockReset();
} );

describe( 'Log downloads (parity slice 12)', () => {
	function saving() {
		const created = URL.createObjectURL;
		const revoked = URL.revokeObjectURL;
		URL.createObjectURL = jest.fn( () => 'blob:log' );
		URL.revokeObjectURL = jest.fn();
		const clicked = [];
		const click = jest
			.spyOn( window.HTMLAnchorElement.prototype, 'click' )
			.mockImplementation( function () {
				clicked.push( this.download );
			} );
		return {
			clicked,
			restore() {
				click.mockRestore();
				URL.createObjectURL = created;
				URL.revokeObjectURL = revoked;
			},
		};
	}

	const HEAD = 'record,status,source_key\r\n';
	// A fetch Response as apiFetch gives it unparsed: the headers by name, and the body.
	const csv = (
		name,
		rows = 1,
		body = `${ HEAD }1,created,"two\r\nlines"\r\n`
	) => ( {
		headers: {
			get: ( header ) =>
				( {
					'content-disposition': `attachment; filename="${ name }"`,
					'x-flux-log-rows': String( rows ),
				} )[ header.toLowerCase() ] ?? null,
		},
		text: () => Promise.resolve( body ),
	} );

	it( "downloads an import's log, and its failed records when some failed", async () => {
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'GET jobs/4/log.csv': csv( 'fluximporter-4.csv' ),
			'GET jobs/4/log.csv?status=failed': csv( 'fluximporter-4.csv' ),
		} );
		const save = saving();
		try {
			render(
				<JobsTab
					list={ ready( [
						job( {
							id: 4,
							counters: { created: 1, failed: 2 },
						} ),
						job( { id: 3, templateName: 'Clean' } ),
					] ) }
				/>
			);
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Download the log of Products',
				} )
			);
			await waitFor( () =>
				expect( save.clicked ).toEqual( [ 'fluximporter-4.csv' ] )
			);
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Download the failed records of Products',
				} )
			);
			await waitFor( () => expect( save.clicked ).toHaveLength( 2 ) );
			expect( calls ).toEqual(
				expect.arrayContaining( [
					'GET jobs/4/log.csv',
					'GET jobs/4/log.csv?status=failed',
				] )
			);
			// An import without failed records offers its log only.
			expect(
				screen.getByRole( 'button', {
					name: 'Download the log of Clean',
				} )
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'button', {
					name: 'Download the failed records of Clean',
				} )
			).not.toBeInTheDocument();
		} finally {
			save.restore();
		}
	} );

	it( 'refuses a log that came up short of the rows the server counted', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			// Two rows counted; the stream stopped after the first, mid-way through the second.
			'GET jobs/4/log.csv': csv(
				'fluximporter-4.csv',
				2,
				`${ HEAD }1,created,A1\r\n2,creat`
			),
		} );
		const save = saving();
		try {
			render( <JobsTab list={ ready( [ job( { id: 4 } ) ] ) } /> );
			fireEvent.click(
				screen.getByRole( 'button', {
					name: 'Download the log of Products',
				} )
			);
			expect(
				await screen.findByText(
					'The log was cut off. Try again, or download one status at a time.'
				)
			).toBeInTheDocument();
			expect( save.clicked ).toEqual( [] );
		} finally {
			save.restore();
		}
	} );

	it( 'counts the records of a log by its lines outside quotes', () => {
		expect( logRows( '' ) ).toBe( 0 );
		expect( logRows( 'record\r\n' ) ).toBe( 0 );
		expect( logRows( 'record\r\n1,"a\r\nb",x\r\n2,"""q""",y\r\n' ) ).toBe(
			2
		);
		expect( logRows( 'record\r\n1,a\r\n2,unfinished' ) ).toBe( 1 );
	} );

	it( 'says why a log could not be downloaded', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			// Unparsed, apiFetch rejects with the response.
			'GET jobs/4/log.csv': () =>
				Promise.reject( {
					json: () =>
						Promise.resolve( {
							code: 'job_not_found',
							message: 'Job not found',
						} ),
				} ),
		} );
		render( <JobsTab list={ ready( [ job( { id: 4 } ) ] ) } /> );
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Download the log of Products',
			} )
		);
		expect(
			await screen.findByText( 'Products was deleted elsewhere.' )
		).toBeInTheDocument();
	} );
} );

describe( 'JobsTab', () => {
	it( 'lists imports with their status, counts and origin, counted from the total', async () => {
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'GET jobs?cursor=1': {
				items: [ job( { id: 0, templateName: 'Older' } ) ],
				hasMore: false,
				total: 2,
			},
		} );
		render(
			<JobsTab
				list={ ready(
					[ job( { origin: 'schedule', status: 'failed' } ) ],
					2
				) }
			/>
		);

		expect(
			screen.getByText(
				( _, el ) =>
					'P' === el?.tagName &&
					'2 imports · 1 failed' === el.textContent
			)
		).toBeInTheDocument();
		const table = screen.getByRole( 'table' );
		expect( within( table ).getByText( 'Products' ) ).toBeInTheDocument();
		expect( within( table ).getByText( 'Schedule' ) ).toBeInTheDocument();
		expect( within( table ).getByText( 'Failed' ) ).toBeInTheDocument();
		expect( table ).toHaveTextContent( '2 created' );
		expect( screen.getByText( '1 of 2' ) ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Load more' } ) );
		expect(
			await within( table ).findByText( 'Older' )
		).toBeInTheDocument();
		expect( calls ).toContain( 'GET jobs?cursor=1' );
		expect(
			screen.queryByRole( 'button', { name: 'Load more' } )
		).not.toBeInTheDocument();
	} );

	it( 'runs an import a request left mid-way from the page until it ends', async () => {
		const steps = [
			job( {
				id: 5,
				status: 'running',
				read: 2,
				more: true,
				updatedAt: '2026-12-01T10:01:00.000Z',
			} ),
			job( {
				id: 5,
				status: 'completed',
				read: 3,
				more: false,
				updatedAt: '2026-12-01T10:02:00.000Z',
			} ),
		];
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'POST jobs/5/run': () => Promise.resolve( steps.shift() ),
		} );
		const list = ready( [
			job( { id: 5, status: 'running', read: 1, counters: {} } ),
		] );
		render( <JobsTab list={ list } /> );

		expect( screen.getByText( '1 of 3 records read' ) ).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Cancel Products' } )
		).toBeInTheDocument();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Run Products' } )
		);

		expect(
			await screen.findByText( 'Products: Completed.' )
		).toBeInTheDocument();
		expect( calls.filter( ( c ) => 'POST jobs/5/run' === c ) ).toHaveLength(
			2
		);
		expect( list.refresh ).toHaveBeenCalled();
	} );

	it( 'asks before cancelling, and says records already written stay', async () => {
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'POST jobs/5/cancel': job( { id: 5, status: 'cancelled' } ),
		} );
		render(
			<JobsTab
				list={ ready( [
					job( { id: 5, status: 'created', origin: 'schedule' } ),
				] ) }
			/>
		);

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Cancel Products' } )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Cancel the import Products?',
		} );
		expect( dialog ).toHaveTextContent( 'Records already written stay.' );
		expect( dialog ).toHaveTextContent( 'Its schedule will be paused.' );
		fireEvent.click(
			within( dialog ).getByRole( 'button', {
				name: 'Cancel the import',
			} )
		);

		expect(
			await screen.findByText( 'Cancelled Products.' )
		).toBeInTheDocument();
		expect( calls ).toContain( 'POST jobs/5/cancel' );
	} );

	it( 'resumes a paused import, then runs it', async () => {
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'POST jobs/5/resume': job( { id: 5, status: 'running' } ),
			'POST jobs/5/run': job( {
				id: 5,
				status: 'completed',
				more: false,
			} ),
		} );
		render(
			<JobsTab list={ ready( [ job( { id: 5, status: 'paused' } ) ] ) } />
		);

		expect(
			screen.queryByRole( 'button', { name: 'Run Products' } )
		).not.toBeInTheDocument();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Resume Products' } )
		);

		await waitFor( () =>
			expect( calls ).toEqual(
				expect.arrayContaining( [
					'POST jobs/5/resume',
					'POST jobs/5/run',
				] )
			)
		);
		expect(
			calls.indexOf( 'POST jobs/5/resume' ) <
				calls.indexOf( 'POST jobs/5/run' )
		).toBe( true );
	} );

	it( "opens a dry run's plan, filters its records and runs the import", async () => {
		const dry = job( {
			id: 7,
			dryRun: true,
			counters: { created: 1, updated: 1, unchanged: 1, failed: 0 },
		} );
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [ dry ], hasMore: false, total: 1 },
			'GET jobs/7/records?after=-1&limit=50': {
				items: [
					{
						seq: 0,
						status: 'planned',
						sourceKey: 'A1',
						action: 'create',
						changes: [
							{
								field: 'post_title',
								before: null,
								after: 'Lamp',
							},
						],
						errors: [],
						warnings: [],
					},
					{
						seq: 1,
						status: 'planned',
						sourceKey: 'A2',
						action: 'update',
						changes: [
							{ field: 'meta:price', before: '7', after: 8 },
						],
						errors: [],
						warnings: [],
					},
					{
						seq: 2,
						status: 'planned',
						sourceKey: 'A3',
						action: 'unchanged',
						changes: [],
						errors: [],
						warnings: [],
					},
				],
				hasMore: false,
				total: 3,
			},
			'GET jobs/7/records?after=-1&limit=50&filter=change': {
				items: [],
				hasMore: false,
				total: 2,
			},
			'POST jobs/7/start': job( {
				id: 8,
				status: 'created',
				dryRunOf: 7,
			} ),
			'POST jobs/8/run': job( {
				id: 8,
				status: 'completed',
				more: false,
			} ),
		} );
		render( <JobsTab list={ ready( [] ) } /> );

		fireEvent.click( await screen.findByText( 'Dry runs: 1' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View plan of Products' } )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Dry run of Products',
		} );
		expect( dialog ).toHaveTextContent( 'What the import would do' );
		expect( dialog ).toHaveTextContent( '1 to create' );
		expect( dialog ).toHaveTextContent( '1 to update' );
		expect(
			await within( dialog ).findByText( 'meta:price: 7 → 8' )
		).toBeInTheDocument();
		expect(
			within( dialog ).getByText( 'post_title: — → Lamp' )
		).toBeInTheDocument();
		expect( within( dialog ).getByText( 'Unchanged' ) ).toBeInTheDocument();

		fireEvent.change( within( dialog ).getByLabelText( 'Show records' ), {
			target: { value: 'change' },
		} );
		await waitFor( () =>
			expect( calls ).toContain(
				'GET jobs/7/records?after=-1&limit=50&filter=change'
			)
		);

		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Run import' } )
		);
		await waitFor( () => expect( calls ).toContain( 'POST jobs/8/run' ) );
		expect( calls ).toContain( 'POST jobs/7/start' );
		expect(
			screen.queryByRole( 'dialog', { name: 'Dry run of Products' } )
		).not.toBeInTheDocument();
	} );

	it( 'offers no Run import for a dry run that read nothing, and says why', async () => {
		const dry = job( { id: 7, dryRun: true, read: 0, counters: {} } );
		answer( {
			'GET jobs?dryRun=1': { items: [ dry ], hasMore: false, total: 1 },
			'GET jobs/7/records?after=-1&limit=50': {
				items: [],
				hasMore: false,
				total: 0,
			},
		} );
		render( <JobsTab list={ ready( [] ) } /> );

		fireEvent.click( await screen.findByText( 'Dry runs: 1' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View plan of Products' } )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Dry run of Products',
		} );
		expect(
			within( dialog ).getByRole( 'button', { name: 'Run import' } )
		).toBeDisabled();
		expect( dialog ).toHaveTextContent(
			'Nothing to import: the source has no records the import can read.'
		);
		expect(
			await within( dialog ).findByText( 'No records match this filter.' )
		).toBeInTheDocument();
	} );

	it( 'has no axe violations, with rows and with a plan open', async () => {
		const dry = job( { id: 7, dryRun: true } );
		answer( {
			'GET jobs?dryRun=1': { items: [ dry ], hasMore: false, total: 1 },
			'GET jobs/7/records?after=-1&limit=50': {
				items: [
					{
						seq: 0,
						status: 'failed',
						sourceKey: null,
						action: null,
						changes: [],
						errors: [
							{
								field: 'meta:price',
								code: 'not_a_number',
								message: 'Not a number',
							},
						],
						warnings: [],
					},
				],
				hasMore: true,
				total: 60,
			},
		} );
		const { container } = render(
			<JobsTab
				list={ ready(
					[
						job( { id: 5, status: 'running', read: 1 } ),
						job( { id: 4, status: 'paused' } ),
						job( { id: 3 } ),
					],
					30
				) }
			/>
		);
		fireEvent.click( await screen.findByText( 'Dry runs: 1' ) );
		let results;
		await act( async () => {
			results = await axe( container );
		} );
		expect( results ).toHaveNoViolations();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'View plan of Products' } )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Dry run of Products',
		} );
		expect(
			await within( dialog ).findByText( 'meta:price: Not a number' )
		).toBeInTheDocument();
		await act( async () => {
			results = await axe( document.body );
		} );
		expect( results ).toHaveNoViolations();
	} );
} );

describe( 'JobsTab after review', () => {
	afterEach( () => {
		jest.useRealTimers();
	} );

	it( 'waits longer each time another process holds the import, then says so', async () => {
		jest.useFakeTimers();
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'POST jobs/5/run': job( {
				id: 5,
				status: 'running',
				read: 1,
				more: true,
				busy: true,
			} ),
		} );
		render(
			<JobsTab
				list={ ready( [
					job( { id: 5, status: 'running', read: 1 } ),
				] ) }
			/>
		);
		const runs = () => calls.filter( ( c ) => 'POST jobs/5/run' === c );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Run Products' } )
		);
		await act( async () => {} );
		expect( runs() ).toHaveLength( 1 );
		await act( async () => {
			jest.advanceTimersByTime( 999 );
		} );
		expect( runs() ).toHaveLength( 1 );
		await act( async () => {
			jest.advanceTimersByTime( 1 );
		} );
		expect( runs() ).toHaveLength( 2 );
		await act( async () => {
			jest.advanceTimersByTime( 1999 );
		} );
		expect( runs() ).toHaveLength( 2 );
		for ( let i = 0; i < 20; i++ ) {
			await act( async () => {
				jest.advanceTimersByTime( 8000 );
			} );
		}
		expect( runs() ).toHaveLength( 10 );
		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Another process is running Products. The list shows how far it got.'
		);
	} );

	it( 'backs off while another process holds a dry run the plan is checking', async () => {
		jest.useFakeTimers();
		const dry = job( {
			id: 7,
			dryRun: true,
			status: 'running',
			read: 0,
			counters: {},
		} );
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [ dry ], hasMore: false, total: 1 },
			'POST jobs/7/run': { ...dry, more: true, busy: true },
		} );
		render( <JobsTab list={ ready( [] ) } /> );
		fireEvent.click( await screen.findByText( 'Dry runs: 1' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View plan of Products' } )
		);
		await act( async () => {} );
		expect( calls.filter( ( c ) => 'POST jobs/7/run' === c ) ).toHaveLength(
			1
		);
		await act( async () => {
			jest.advanceTimersByTime( 500 );
		} );
		expect( calls.filter( ( c ) => 'POST jobs/7/run' === c ) ).toHaveLength(
			1
		);
	} );

	it( 'hides the zero counts of a plan, and says when nothing changes', async () => {
		const dry = job( {
			id: 7,
			dryRun: true,
			counters: { created: 2, updated: 0, unchanged: 0, failed: 0 },
		} );
		const none = job( {
			id: 9,
			dryRun: true,
			templateName: 'Pages',
			counters: { created: 0, updated: 0, unchanged: 0, failed: 0 },
		} );
		answer( {
			'GET jobs?dryRun=1': {
				items: [ dry, none ],
				hasMore: false,
				total: 2,
			},
			'GET jobs/7/records?after=-1&limit=50': {
				items: [],
				hasMore: false,
				total: 0,
			},
			'GET jobs/9/records?after=-1&limit=50': {
				items: [],
				hasMore: false,
				total: 0,
			},
		} );
		render( <JobsTab list={ ready( [] ) } /> );
		fireEvent.click( await screen.findByText( 'Dry runs: 2' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View plan of Products' } )
		);
		let dialog = screen.getByRole( 'dialog', {
			name: 'Dry run of Products',
		} );
		expect( dialog ).toHaveTextContent( '2 to create' );
		expect( dialog ).not.toHaveTextContent( '0 to update' );
		expect( dialog ).not.toHaveTextContent( '0 filtered out' );
		await within( dialog ).findByText( 'No records match this filter.' );
		fireEvent.click( within( dialog ).getByText( 'Close' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View plan of Pages' } )
		);
		dialog = screen.getByRole( 'dialog', { name: 'Dry run of Pages' } );
		expect( dialog ).toHaveTextContent( 'No changes' );
		expect( dialog ).not.toHaveTextContent( '0 to create' );
		await within( dialog ).findByText( 'No records match this filter.' );
	} );

	it( 'reads what the missing phase removes, in the list and the plan', async () => {
		const dry = job( {
			id: 7,
			dryRun: true,
			counters: { created: 0, updated: 0, unchanged: 3, removed: 2 },
		} );
		answer( {
			'GET jobs?dryRun=1': { items: [ dry ], hasMore: false, total: 1 },
			'GET jobs/7/records?after=-1&limit=50': {
				items: [
					{
						seq: 3,
						status: 'planned',
						sourceKey: 'K4',
						entityId: 14,
						action: 'trash',
						changes: [
							{
								field: 'status',
								before: 'publish',
								after: 'trashed',
							},
						],
						errors: [],
						warnings: [],
					},
					{
						seq: 4,
						status: 'unchanged',
						sourceKey: 'K5',
						entityId: 15,
						action: null,
						changes: [],
						errors: [],
						warnings: [
							{
								code: 'missing_edited',
								message:
									'Left alone: the entry changed after the import last wrote it (an editor or another process)',
							},
						],
					},
				],
				hasMore: false,
				total: 2,
			},
		} );
		render(
			<JobsTab
				list={ ready( [
					job( {
						counters: { updated: 1, unchanged: 2, removed: 2 },
					} ),
				] ) }
			/>
		);
		expect( screen.getByRole( 'table' ) ).toHaveTextContent(
			'1 updated · 2 removed'
		);

		fireEvent.click( await screen.findByText( 'Dry runs: 1' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View plan of Products' } )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Dry run of Products',
		} );
		expect( dialog ).toHaveTextContent( '2 to remove' );
		expect(
			await within( dialog ).findByText( 'Move to Trash' )
		).toBeInTheDocument();
		expect( dialog ).toHaveTextContent( 'status: publish → trashed' );
		expect( within( dialog ).getByText( 'Unchanged' ) ).toBeInTheDocument();
		expect( dialog ).toHaveTextContent(
			'Left alone: the entry changed after the import last wrote it'
		);
	} );

	it( 'moves focus to the row when Run ends and its button goes', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'POST jobs/5/run': job( {
				id: 5,
				status: 'completed',
				more: false,
				updatedAt: '2026-12-01T10:02:00.000Z',
			} ),
		} );
		render(
			<JobsTab
				list={ ready( [
					job( { id: 5, status: 'running', read: 1 } ),
				] ) }
			/>
		);
		const button = screen.getByRole( 'button', { name: 'Run Products' } );
		button.focus();
		fireEvent.click( button );

		expect(
			await screen.findByText( 'Products: Completed.' )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Run Products' } )
		).not.toBeInTheDocument();
		expect(
			screen.getByText( 'Products', { selector: '[data-job="5"]' } )
		).toHaveFocus();
	} );

	it( 'moves focus to the row when a cancel removes its buttons, and says it once', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'POST jobs/5/cancel': job( { id: 5, status: 'cancelled' } ),
		} );
		const before = ready( [ job( { id: 5, status: 'created' } ) ] );
		const after = ready( [ job( { id: 5, status: 'cancelled' } ) ] );
		const { rerender } = render( <JobsTab list={ before } /> );
		before.refresh.mockImplementation( () =>
			rerender( <JobsTab list={ after } /> )
		);
		const cancel = screen.getByRole( 'button', {
			name: 'Cancel Products',
		} );
		cancel.focus();
		fireEvent.click( cancel );
		fireEvent.click(
			within( screen.getByRole( 'dialog' ) ).getByRole( 'button', {
				name: 'Cancel the import',
			} )
		);

		expect(
			await screen.findByText( 'Cancelled Products.' )
		).toBeInTheDocument();
		await waitFor( () =>
			expect(
				screen.getByText( 'Products', { selector: '[data-job="5"]' } )
			).toHaveFocus()
		);
	} );

	it( 'focuses the first new row after Load more, and pages by the last answer', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'GET jobs?cursor=3': {
				items: [ job( { id: 1, templateName: 'Older' } ) ],
				hasMore: false,
				total: 4,
			},
		} );
		render( <JobsTab list={ ready( [ job( { id: 3 } ) ], 4 ) } /> );

		const more = screen.getByRole( 'button', { name: 'Load more' } );
		more.focus();
		fireEvent.click( more );

		expect( await screen.findByText( 'Older' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Load more' } )
		).not.toBeInTheDocument();
		expect(
			screen.getByText( 'Older', { selector: '[data-job="1"]' } )
		).toHaveFocus();
	} );

	it( 'offers no Resume or Run when the file the import reads is gone', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
		} );
		render(
			<JobsTab
				list={ ready( [
					job( {
						id: 5,
						status: 'failed',
						sourceStored: false,
						error: {
							code: 'source_missing',
							message:
								'The file this job reads is no longer stored',
						},
					} ),
					job( { id: 6, status: 'created', sourceStored: false } ),
				] ) }
			/>
		);

		expect(
			screen.queryByRole( 'button', { name: /^Resume/ } )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: /^Run/ } )
		).not.toBeInTheDocument();
		expect(
			screen.getAllByRole( 'button', { name: 'Cancel Products' } )
		).toHaveLength( 2 );
		expect(
			screen.getByText(
				'The file this import reads is no longer stored.'
			)
		).toBeInTheDocument();
		await act( async () => {} );
	} );

	it( 'says why an import with too few records failed, and offers no Resume', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
		} );
		render(
			<JobsTab
				list={ ready( [
					job( {
						id: 5,
						status: 'failed',
						origin: 'schedule',
						read: 0,
						counters: {},
						minRecords: 50,
						error: {
							code: 'TOO_FEW_RECORDS',
							message:
								'The source has 3 records; this import needs at least 50',
						},
					} ),
				] ) }
			/>
		);

		expect(
			screen.getByText(
				'The source has 3 records; this import needs at least 50'
			)
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: /^Resume/ } )
		).not.toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Cancel Products' } )
		).toBeInTheDocument();
		await act( async () => {} );
	} );

	it( 'shows the warnings an import carries, such as its fetch’s (connectors.md D49)', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
		} );
		render(
			<JobsTab
				list={ ready( [
					job( {
						id: 6,
						warnings: [
							'Shopify answered with API version 2027-01, not 2026-10: update Flux Importer Pro',
							'Collection prints has more than 250 products; only the first 250 are listed',
						],
					} ),
				] ) }
			/>
		);

		expect(
			screen.getByText(
				'Shopify answered with API version 2027-01, not 2026-10: update Flux Importer Pro'
			)
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'Collection prints has more than 250 products; only the first 250 are listed'
			)
		).toBeInTheDocument();
		await act( async () => {} );
	} );

	it( 'shows a job’s first two warnings, and the rest behind their count', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
		} );
		render(
			<JobsTab
				list={ ready( [
					job( {
						id: 7,
						warnings: [ 'First', 'Second', 'Third', 'Fourth' ],
					} ),
				] ) }
			/>
		);

		expect( screen.getByText( 'First' ) ).toBeVisible();
		expect( screen.getByText( 'Second' ) ).toBeVisible();
		// The rest, the runtime warnings added last among them, open from the count.
		expect( screen.getByText( 'Fourth' ) ).not.toBeVisible();
		fireEvent.click( screen.getByText( 'And 2 more warnings' ) );
		expect( screen.getByText( 'Third' ) ).toBeVisible();
		expect( screen.getByText( 'Fourth' ) ).toBeVisible();
		await act( async () => {} );
	} );

	it( 'reads the list again for a running import only, and not for one waiting to start', async () => {
		jest.useFakeTimers();
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
		} );
		const waiting = ready( [ job( { id: 6, status: 'created' } ) ] );
		const { unmount } = render( <JobsTab list={ waiting } /> );
		await act( async () => {
			jest.advanceTimersByTime( 12000 );
		} );
		expect( waiting.refresh ).not.toHaveBeenCalled();
		unmount();

		const running = ready( [ job( { id: 5, status: 'running' } ) ] );
		render( <JobsTab list={ running } /> );
		await act( async () => {
			jest.advanceTimersByTime( 5000 );
		} );
		expect( running.refresh ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'keeps its live regions mounted before they have anything to say', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
		} );
		render( <JobsTab list={ ready( [ job() ] ) } /> );

		expect( screen.getByRole( 'status' ) ).toBeEmptyDOMElement();
		expect( screen.getByRole( 'alert' ) ).toBeEmptyDOMElement();
		await act( async () => {} );
	} );

	it( 'shows the rows of the filter chosen last, whatever answers first', async () => {
		const dry = job( { id: 7, dryRun: true } );
		let slow;
		const row = ( seq, key, status ) => ( {
			seq,
			status,
			sourceKey: key,
			action: 'failed' === status ? null : 'create',
			changes: [],
			errors: [],
			warnings: [],
		} );
		answer( {
			'GET jobs?dryRun=1': { items: [ dry ], hasMore: false, total: 1 },
			'GET jobs/7/records?after=-1&limit=50': () =>
				new Promise( ( resolve ) => {
					slow = () =>
						resolve( {
							items: [ row( 0, 'ALL-1', 'planned' ) ],
							hasMore: false,
							total: 1,
						} );
				} ),
			'GET jobs/7/records?after=-1&limit=50&status=failed': {
				items: [ row( 1, 'FAILED-1', 'failed' ) ],
				hasMore: false,
				total: 1,
			},
		} );
		render( <JobsTab list={ ready( [] ) } /> );
		fireEvent.click( await screen.findByText( 'Dry runs: 1' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View plan of Products' } )
		);
		const dialog = screen.getByRole( 'dialog' );
		fireEvent.change( within( dialog ).getByLabelText( 'Show records' ), {
			target: { value: 'failed' },
		} );
		expect(
			await within( dialog ).findByText( 'FAILED-1' )
		).toBeInTheDocument();
		await act( async () => slow() );

		expect( within( dialog ).getByText( 'FAILED-1' ) ).toBeInTheDocument();
		expect(
			within( dialog ).queryByText( 'ALL-1' )
		).not.toBeInTheDocument();
	} );

	it( 'starts the import once however often Run import is pressed', async () => {
		const dry = job( { id: 7, dryRun: true } );
		let started;
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [ dry ], hasMore: false, total: 1 },
			'GET jobs/7/records?after=-1&limit=50': {
				items: [],
				hasMore: false,
				total: 0,
			},
			'POST jobs/7/start': () =>
				new Promise( ( resolve ) => {
					started = () =>
						resolve( job( { id: 8, status: 'created' } ) );
				} ),
			'POST jobs/8/run': job( { id: 8, more: false } ),
		} );
		render( <JobsTab list={ ready( [] ) } /> );
		fireEvent.click( await screen.findByText( 'Dry runs: 1' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View plan of Products' } )
		);
		const runImport = within( screen.getByRole( 'dialog' ) ).getByRole(
			'button',
			{ name: 'Run import' }
		);
		fireEvent.click( runImport );
		fireEvent.click( runImport );
		await act( async () => started() );

		expect(
			calls.filter( ( c ) => 'POST jobs/7/start' === c )
		).toHaveLength( 1 );
	} );

	it( 'says Cancelled once when the page was running the import', async () => {
		let step;
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'POST jobs/5/run': () =>
				new Promise( ( resolve ) => {
					step = resolve;
				} ),
			'POST jobs/5/cancel': job( { id: 5, status: 'cancelled' } ),
		} );
		render(
			<JobsTab
				list={ ready( [
					job( { id: 5, status: 'running', read: 1 } ),
				] ) }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Run Products' } )
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Cancel Products' } )
		);
		fireEvent.click(
			within( screen.getByRole( 'dialog' ) ).getByRole( 'button', {
				name: 'Cancel the import',
			} )
		);
		expect(
			await screen.findByText( 'Cancelled Products.' )
		).toBeInTheDocument();
		await act( async () =>
			step(
				job( {
					id: 5,
					status: 'cancelled',
					more: false,
					updatedAt: '2026-12-01T10:03:00.000Z',
				} )
			)
		);

		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'Cancelled Products.'
		);
	} );

	it( 'keeps what Load more read when the list is read again meanwhile', async () => {
		let second;
		let asked = 0;
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'GET jobs?cursor=5': {
				items: [ job( { id: 4, templateName: 'Fourth' } ) ],
				hasMore: true,
				total: 3,
			},
			'GET jobs?cursor=4': () => {
				asked += 1;
				const page = {
					items: [ job( { id: 3, templateName: 'Third' } ) ],
					hasMore: false,
					total: 3,
				};
				return 1 === asked
					? new Promise( ( resolve ) => {
							second = () => resolve( page );
					  } )
					: Promise.resolve( page );
			},
		} );
		const first = ready( [ job( { id: 5 } ) ], 3 );
		const { rerender } = render( <JobsTab list={ first } /> );
		fireEvent.click( screen.getByRole( 'button', { name: 'Load more' } ) );
		expect( await screen.findByText( 'Fourth' ) ).toBeInTheDocument();

		fireEvent.click( screen.getByRole( 'button', { name: 'Load more' } ) );
		await act( async () => {} );
		// The first page is read again (a poll, or a run ending) while that Load more waits.
		rerender( <JobsTab list={ ready( [ job( { id: 5 } ) ], 3 ) } /> );
		await act( async () => {} );
		await act( async () => second() );

		expect( await screen.findByText( 'Third' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Load more' } )
		).not.toBeInTheDocument();
	} );

	it( 'forgets the row to focus when the read that took over Load more fails', async () => {
		let release;
		let asked = 0;
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'GET jobs?cursor=3': () => {
				asked += 1;
				const page = {
					items: [ job( { id: 1, templateName: 'Older' } ) ],
					hasMore: false,
					total: 2,
				};
				if ( 1 === asked ) {
					return new Promise( ( resolve ) => {
						release = () => resolve( page );
					} );
				}
				return 2 === asked
					? Promise.reject( new Error( 'offline' ) )
					: Promise.resolve( page );
			},
		} );
		const { rerender } = render(
			<JobsTab list={ ready( [ job( { id: 3 } ) ], 2 ) } />
		);
		const more = screen.getByRole( 'button', { name: 'Load more' } );
		more.focus();
		fireEvent.click( more );
		await act( async () => {} );

		// A poll reads the list again while Load more waits, and that read fails.
		rerender( <JobsTab list={ ready( [ job( { id: 3 } ) ], 2 ) } /> );
		await act( async () => {} );
		await act( async () => release() );
		// A later poll succeeds: it shows the row, but focus doesn't jump to it.
		rerender( <JobsTab list={ ready( [ job( { id: 3 } ) ], 2 ) } /> );

		expect( await screen.findByText( 'Older' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'Older', { selector: '[data-job="1"]' } )
		).not.toHaveFocus();
	} );

	it( 'keeps the focus Load more wants when an older read fails after it', async () => {
		let failOlder;
		let releaseThird;
		let fifth = 0;
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'GET jobs?cursor=5': () => {
				fifth += 1;
				const page = {
					items: [ job( { id: 4, templateName: 'Fourth' } ) ],
					hasMore: true,
					total: 3,
				};
				// The second read is a poll's, which fails once Load more has taken over.
				return 2 === fifth
					? new Promise( ( _, reject ) => {
							failOlder = () => reject( new Error( 'offline' ) );
					  } )
					: Promise.resolve( page );
			},
			'GET jobs?cursor=4': () =>
				new Promise( ( resolve ) => {
					releaseThird = () =>
						resolve( {
							items: [ job( { id: 3, templateName: 'Third' } ) ],
							hasMore: false,
							total: 3,
						} );
				} ),
		} );
		const { rerender } = render(
			<JobsTab list={ ready( [ job( { id: 5 } ) ], 3 ) } />
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'Load more' } ) );
		expect( await screen.findByText( 'Fourth' ) ).toBeInTheDocument();

		// A poll reads the list again; before it answers, Load more is pressed.
		rerender( <JobsTab list={ ready( [ job( { id: 5 } ) ], 3 ) } /> );
		await act( async () => {} );
		const more = screen.getByRole( 'button', { name: 'Load more' } );
		more.focus();
		fireEvent.click( more );
		await act( async () => {} );
		// The poll's read fails after Load more took over: it is superseded, and says nothing.
		await act( async () => failOlder() );
		await act( async () => releaseThird() );

		expect( await screen.findByText( 'Third' ) ).toBeInTheDocument();
		await waitFor( () =>
			expect(
				screen.getByText( 'Third', { selector: '[data-job="3"]' } )
			).toHaveFocus()
		);
	} );
} );

describe( 'A link to one import', () => {
	afterEach( () => window.history.replaceState( null, '', '/' ) );

	it( 'focuses the row the run log links to', async () => {
		answer( { 'GET jobs?dryRun=1': { items: [], total: 0 } } );
		window.history.replaceState(
			null,
			'',
			'/wp-admin/admin.php?page=flux-importer&tab=jobs&job=7'
		);
		render(
			<JobsTab
				list={ ready( [
					job( { id: 8, origin: 'schedule' } ),
					job( { id: 7, origin: 'schedule' } ),
				] ) }
			/>
		);
		await waitFor( () =>
			expect( document.querySelector( '[data-job="7"]' ) ).toHaveFocus()
		);
	} );
} );

describe( 'Run again on the same file (WordPress Task 30)', () => {
	const sourced = ( fields = {} ) =>
		job( {
			id: 5,
			staged: true,
			source: { kind: 'source', id: 's1' },
			publish: false,
			...fields,
		} );

	it( 'Run again on the same file starts a dry run', async () => {
		let body = null;
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'GET jobs/5': sourced( { template: { version: 1 } } ),
			'POST jobs': ( request ) => {
				body = request.data;
				return Promise.resolve(
					job( {
						id: 9,
						dryRun: true,
						status: 'created',
						read: 0,
						counters: {},
					} )
				);
			},
			'POST jobs/9/run': job( {
				id: 9,
				dryRun: true,
				status: 'completed',
				more: false,
				counters: { created: 0, updated: 0, unchanged: 3 },
			} ),
			'GET jobs/9/records?after=-1&limit=50': {
				items: [],
				hasMore: false,
				total: 0,
			},
			'POST jobs/9/start': job( {
				id: 10,
				status: 'created',
				dryRunOf: 9,
			} ),
			'POST jobs/10/run': job( {
				id: 10,
				status: 'completed',
				more: false,
			} ),
		} );
		render( <JobsTab list={ ready( [ sourced() ] ) } /> );

		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Dry run the whole file of Products again',
			} )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Dry run of Products',
		} );
		expect( body ).toEqual( {
			sourceId: 's1',
			reuseStaged: true,
			dryRun: true,
			templateId: 't1',
			publish: false,
			origin: 'wizard',
		} );
		await waitFor( () => expect( calls ).toContain( 'POST jobs/9/run' ) );
		const run = within( dialog ).getByRole( 'button', {
			name: 'Run import',
		} );
		await waitFor( () => expect( run ).toBeEnabled() );
		fireEvent.click( run );
		await waitFor( () => expect( calls ).toContain( 'POST jobs/10/run' ) );
		expect( calls ).toContain( 'POST jobs/9/start' );
	} );

	it( 'is offered only once an import ended and while its file is the latest fetch', async () => {
		answer( { 'GET jobs?dryRun=1': { items: [], total: 0 } } );
		render(
			<JobsTab
				list={ ready( [
					sourced( { id: 1, templateName: 'Ended' } ),
					sourced( {
						id: 2,
						templateName: 'Failed',
						status: 'failed',
					} ),
					sourced( {
						id: 3,
						templateName: 'Fetched since',
						staged: false,
					} ),
					sourced( {
						id: 4,
						templateName: 'Running',
						status: 'running',
					} ),
					job( { id: 6, templateName: 'Uploaded' } ),
				] ) }
			/>
		);
		const offered = screen
			.queryAllByRole( 'button', { name: /^Dry run the whole file of/ } )
			.map( ( b ) => b.getAttribute( 'aria-label' ) );
		expect( offered ).toEqual( [
			'Dry run the whole file of Ended again',
			'Dry run the whole file of Failed again',
		] );
		await act( async () => {} );
	} );

	it( "runs a one-off import's own template again", async () => {
		let body = null;
		const template = { version: 1, source: { format: 'csv' } };
		answer( {
			'GET jobs?dryRun=1': { items: [], total: 0 },
			'GET jobs/5': sourced( {
				templateId: '',
				templateName: null,
				template,
			} ),
			'POST jobs': ( request ) => {
				body = request.data;
				return Promise.resolve(
					job( {
						id: 9,
						dryRun: true,
						status: 'completed',
						more: false,
					} )
				);
			},
			'GET jobs/9/records?after=-1&limit=50': {
				items: [],
				hasMore: false,
				total: 0,
			},
		} );
		render(
			<JobsTab
				list={ ready( [
					sourced( { templateId: '', templateName: null } ),
				] ) }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Dry run the whole file of One-off import again',
			} )
		);
		await screen.findByRole( 'dialog' );
		expect( body ).toEqual( {
			sourceId: 's1',
			reuseStaged: true,
			dryRun: true,
			template,
			publish: false,
			origin: 'wizard',
		} );
	} );

	it( 'says when the file is no longer stored, and reads the list again', async () => {
		const list = ready( [ sourced() ] );
		answer( {
			'GET jobs?dryRun=1': { items: [], total: 0 },
			'GET jobs/5': sourced(),
			'POST jobs': () =>
				Promise.reject( {
					code: 'no_staged_file',
					message:
						'The source "Feed" has no staged file to run again; fetch it first',
					data: { status: 409 },
				} ),
		} );
		render( <JobsTab list={ list } /> );
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Dry run the whole file of Products again',
			} )
		);
		expect(
			await screen.findByText(
				'The file from the last fetch is no longer stored. Fetch the source again, then run the import.'
			)
		).toBeInTheDocument();
		expect( list.refresh ).toHaveBeenCalled();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
	} );

	it( 'says no record has the key, and offers no Resume', async () => {
		const dry = job( {
			id: 7,
			dryRun: true,
			status: 'failed',
			read: 3,
			counters: {},
			onlyKey: 'KN9',
			error: {
				code: 'KEY_NOT_FOUND',
				message: 'No record in the file has the key "KN9"',
			},
		} );
		answer( {
			'GET jobs?dryRun=1': { items: [ dry ], hasMore: false, total: 1 },
			'GET jobs/7/records?after=-1&limit=50': {
				items: [],
				hasMore: false,
				total: 0,
			},
		} );
		render(
			<JobsTab
				list={ ready( [
					job( {
						id: 5,
						status: 'failed',
						error: dry.error,
						counters: {},
					} ),
				] ) }
			/>
		);
		expect(
			screen.queryByRole( 'button', { name: /^Resume/ } )
		).not.toBeInTheDocument();
		fireEvent.click( await screen.findByText( 'Dry runs: 1' ) );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'View plan of Products' } )
		);
		const dialog = screen.getByRole( 'dialog', {
			name: 'Dry run of Products',
		} );
		expect( dialog ).toHaveTextContent(
			'No record in the file has this key, so nothing was imported. A file from a paged feed may hold only some of its pages.'
		);
		expect(
			within( dialog ).getByRole( 'button', { name: 'Run import' } )
		).toBeDisabled();
		await act( async () => {} );
	} );
} );

describe( 'A link to a dry run (WordPress Task 31)', () => {
	afterEach( () => window.history.replaceState( null, '', '/' ) );

	const at = ( query ) =>
		window.history.replaceState(
			null,
			'',
			`/wp-admin/admin.php?page=flux-importer&tab=jobs&${ query }`
		);

	it( 'opens the plan of the dry run "Re-import this post" started', async () => {
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [], total: 0 },
			'GET jobs/12': job( {
				id: 12,
				dryRun: true,
				status: 'created',
				onlyKey: 'RB2',
				read: 0,
				counters: {},
			} ),
			'POST jobs/12/run': job( {
				id: 12,
				dryRun: true,
				status: 'completed',
				more: false,
				onlyKey: 'RB2',
				counters: { created: 0, updated: 0, unchanged: 1 },
			} ),
			'GET jobs/12/records?after=-1&limit=50': {
				items: [],
				hasMore: false,
				total: 0,
			},
		} );
		at( 'plan=12' );
		render( <JobsTab list={ ready( [ job() ] ) } /> );

		const dialog = await screen.findByRole( 'dialog', {
			name: 'Dry run of Products',
		} );
		await waitFor( () => expect( calls ).toContain( 'POST jobs/12/run' ) );
		await waitFor( () =>
			expect(
				within( dialog ).getByRole( 'button', { name: 'Run import' } )
			).toBeEnabled()
		);
		// A reload doesn't open it again.
		expect( window.location.search ).not.toContain( 'plan=' );
	} );

	it( 'says so when the linked job is not a dry run, or is gone', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], total: 0 },
			'GET jobs/3': job( { id: 3 } ),
		} );
		at( 'plan=3' );
		const { unmount } = render( <JobsTab list={ ready( [ job() ] ) } /> );
		expect(
			await screen.findByText( /The dry run to open was not found/ )
		).toBeInTheDocument();
		expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument();
		unmount();

		answer( { 'GET jobs?dryRun=1': { items: [], total: 0 } } );
		at( 'plan=99' );
		render( <JobsTab list={ ready( [ job() ] ) } /> );
		expect(
			await screen.findByText( /The dry run to open was not found/ )
		).toBeInTheDocument();
	} );
} );
