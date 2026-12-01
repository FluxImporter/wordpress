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
