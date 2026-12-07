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
import { setLocaleData } from '@wordpress/i18n';
import { axe, toHaveNoViolations } from 'jest-axe';
import { JobsTab } from '../JobsTab.jsx';

expect.extend( toHaveNoViolations );

const NO_ROUTE = { code: 'rest_no_route', data: { status: 404 } };

const PLAN = { toDelete: 2, toRestore: 1, toBringBack: 0, kept: 1, gone: 3 };

function job( fields = {} ) {
	return {
		id: 1,
		kind: 'import',
		status: 'completed',
		dryRun: false,
		templateId: 't1',
		templateName: 'Products',
		origin: 'wizard',
		scheduleId: null,
		journal: true,
		rolledBackBy: null,
		rollbackOf: null,
		plan: null,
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

function rollback( fields = {} ) {
	return job( {
		kind: 'rollback',
		journal: false,
		rollbackOf: 1,
		recordTotal: 7,
		read: 0,
		counters: { reverted: 0, unchanged: 0, conflict: 0, failed: 0 },
		plan: { toDelete: 0, toRestore: 0, toBringBack: 0, kept: 0, gone: 0 },
		...fields,
	} );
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
 * Answers apiFetch by "METHOD route"; a function is called with the request. A missing route is
 * the 404 of a route that doesn't exist.
 *
 * @param {Object} routes Answers by "METHOD route".
 * @return {Object[]} The requests made, in order, with their data.
 */
function answer( routes ) {
	const calls = [];
	apiFetch.mockImplementation( ( request ) => {
		const route = request.path.replace( /^\/flux-importer\/v1\//, '' );
		const key = `${ request.method ?? 'GET' } ${ route }`;
		calls.push( { key, data: request.data } );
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

/**
 * The routes of a dry rollback (id 8) that counts `PLAN`, then a real one (id 9) that does it.
 *
 * @param {Object} extra Routes to add or replace.
 * @return {Object} The routes.
 */
function rollbackRoutes( extra = {} ) {
	return {
		'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
		'POST jobs/1/rollback': ( request ) =>
			Promise.resolve(
				request.data.dryRun
					? rollback( { id: 8, dryRun: true, status: 'created' } )
					: rollback( { id: 9, status: 'created' } )
			),
		'POST jobs/8/run': rollback( {
			id: 8,
			dryRun: true,
			status: 'completed',
			read: 7,
			more: false,
			plan: PLAN,
		} ),
		'POST jobs/9/run': rollback( {
			id: 9,
			status: 'completed',
			read: 7,
			more: false,
			plan: PLAN,
		} ),
		...extra,
	};
}

beforeEach( () => {
	apiFetch.mockReset();
} );

describe( 'Rolling back an import', () => {
	it( 'checks with a dry rollback, sums it up without zero counts, then rolls back once', async () => {
		const calls = answer( rollbackRoutes() );
		const list = ready( [ job( { scheduleId: 's1' } ) ] );
		render( <JobsTab list={ list } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Roll back Products' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Roll back Products?',
		} );
		expect(
			await within( dialog ).findByText(
				'A dry rollback found 7 entries. 3 will change.'
			)
		).toBeInTheDocument();
		const tiles = within( dialog ).getByRole( 'list' );
		expect( tiles ).toHaveTextContent( '2 to delete' );
		expect( tiles ).toHaveTextContent( 'Created by this import' );
		// Attachments are deleted for good, not moved to the Trash.
		expect( tiles ).toHaveTextContent(
			'Posts go to the Trash; images and files it stored are deleted for good.'
		);
		expect( tiles ).toHaveTextContent( '1 to restore' );
		expect( tiles ).toHaveTextContent( '1 kept' );
		expect( tiles ).not.toHaveTextContent( 'to bring back' );
		expect(
			within( dialog ).getByText( '3 entries are already gone.' )
		).toBeInTheDocument();
		expect(
			within( dialog ).getByText(
				'1 entry was edited since the import, is locked or failed. It is kept as it is.'
			)
		).toBeInTheDocument();
		expect(
			within( dialog ).getByText( 'Its schedule will be paused.' )
		).toBeInTheDocument();
		expect( calls[ 1 ] ).toEqual( {
			key: 'POST jobs/1/rollback',
			data: { dryRun: true, origin: 'wizard' },
		} );

		const confirm = within( dialog ).getByRole( 'button', {
			name: 'Roll back 3 entries',
		} );
		confirm.focus();
		fireEvent.click( confirm );
		fireEvent.click( confirm );

		expect(
			await within( dialog ).findByText( 'Rollback finished.', {
				selector: 'p:not([role])',
			} )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'dialog', { name: 'Rolling back Products' } )
		).toBe( dialog );
		expect(
			calls.filter(
				( c ) => 'POST jobs/1/rollback' === c.key && ! c.data.dryRun
			)
		).toHaveLength( 1 );
		expect( dialog ).toHaveTextContent( '7 of 7 entries' );
		expect( dialog ).toHaveTextContent( 'Deleted2 of 2' );
		expect( dialog ).toHaveTextContent( 'Restored1 of 1' );
		expect( within( dialog ).getByRole( 'status' ) ).toHaveTextContent(
			'Rollback finished.'
		);
		const close = within( dialog ).getByText( 'Close', {
			selector: 'button',
		} );
		expect( close ).toHaveFocus();
		expect( list.refresh ).toHaveBeenCalled();

		fireEvent.click( close );
		await waitFor( () =>
			expect(
				screen.getByText( 'Products', { selector: '[data-job="1"]' } )
			).toHaveFocus()
		);
	} );

	it( 'keeps Roll back unavailable while it checks, and says when nothing would change', async () => {
		let finish;
		answer(
			rollbackRoutes( {
				'POST jobs/8/run': () =>
					new Promise( ( resolve ) => {
						finish = () =>
							resolve(
								rollback( {
									id: 8,
									dryRun: true,
									status: 'completed',
									more: false,
									plan: {
										toDelete: 0,
										toRestore: 0,
										toBringBack: 0,
										kept: 0,
										gone: 2,
									},
								} )
							);
					} ),
			} )
		);
		render( <JobsTab list={ ready( [ job() ] ) } /> );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Roll back Products' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		expect( within( dialog ).getByRole( 'status' ) ).toHaveTextContent(
			'Checking what a rollback would change…'
		);
		const waiting = within( dialog ).getByRole( 'button', {
			name: 'Roll back',
		} );
		expect( waiting ).toHaveAttribute( 'aria-disabled', 'true' );
		fireEvent.click( waiting );
		await act( async () => finish() );

		expect(
			within( dialog ).getByText(
				'The rollback has no entries to change.'
			)
		).toBeInTheDocument();
		expect(
			within( dialog ).getByText( '2 entries are already gone.' )
		).toBeInTheDocument();
		expect(
			within( dialog ).queryByRole( 'list' )
		).not.toBeInTheDocument();
	} );

	it( 'offers only Close when the rollback would change nothing', async () => {
		const calls = answer(
			rollbackRoutes( {
				'POST jobs/8/run': rollback( {
					id: 8,
					dryRun: true,
					status: 'completed',
					more: false,
					plan: {
						toDelete: 0,
						toRestore: 0,
						toBringBack: 0,
						kept: 2,
						gone: 1,
					},
				} ),
			} )
		);
		render( <JobsTab list={ ready( [ job() ] ) } /> );
		const opener = screen.getByRole( 'button', {
			name: 'Roll back Products',
		} );
		fireEvent.click( opener );
		const dialog = await screen.findByRole( 'dialog' );
		await within( dialog ).findByText(
			'A dry rollback found 3 entries. 0 will change.'
		);

		expect(
			within( dialog ).queryByRole( 'button', { name: /^Roll back/ } )
		).not.toBeInTheDocument();
		expect(
			within( dialog ).queryByRole( 'button', {
				name: 'Keep the import',
			} )
		).not.toBeInTheDocument();
		fireEvent.click(
			within( dialog ).getByText( 'Close', { selector: 'button' } )
		);
		await waitFor( () =>
			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument()
		);
		expect(
			calls.filter(
				( c ) => 'POST jobs/1/rollback' === c.key && ! c.data.dryRun
			)
		).toHaveLength( 0 );
		await waitFor( () => expect( opener ).toHaveFocus() );
	} );

	it.each( [
		[
			'Escape',
			( dialog ) => fireEvent.keyDown( dialog, { key: 'Escape' } ),
		],
		[
			'Keep the import',
			( dialog ) =>
				fireEvent.click(
					within( dialog ).getByRole( 'button', {
						name: 'Keep the import',
					} )
				),
		],
	] )( 'gives focus back to Roll back after %s', async ( how, close ) => {
		const calls = answer( rollbackRoutes() );
		render( <JobsTab list={ ready( [ job() ] ) } /> );
		const opener = screen.getByRole( 'button', {
			name: 'Roll back Products',
		} );
		fireEvent.click( opener );
		const dialog = await screen.findByRole( 'dialog' );
		await within( dialog ).findByRole( 'button', {
			name: 'Roll back 3 entries',
		} );

		close( dialog );

		await waitFor( () =>
			expect( screen.queryByRole( 'dialog' ) ).not.toBeInTheDocument()
		);
		await waitFor( () => expect( opener ).toHaveFocus() );
		expect(
			calls.filter(
				( c ) => 'POST jobs/1/rollback' === c.key && ! c.data.dryRun
			)
		).toHaveLength( 0 );
	} );

	it( 'gives focus back to Roll back after Cancel while it checks', async () => {
		answer(
			rollbackRoutes( {
				'POST jobs/8/run': () => new Promise( () => {} ),
			} )
		);
		render( <JobsTab list={ ready( [ job() ] ) } /> );
		const opener = screen.getByRole( 'button', {
			name: 'Roll back Products',
		} );
		fireEvent.click( opener );
		const dialog = await screen.findByRole( 'dialog' );

		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Cancel' } )
		);

		await waitFor( () => expect( opener ).toHaveFocus() );
	} );

	it( 'moves focus to Close when the check it was cancelling finds nothing to change', async () => {
		let finish;
		answer(
			rollbackRoutes( {
				'POST jobs/8/run': () =>
					new Promise( ( resolve ) => {
						finish = resolve;
					} ),
			} )
		);
		render( <JobsTab list={ ready( [ job() ] ) } /> );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Roll back Products' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		const cancel = within( dialog ).getByRole( 'button', {
			name: 'Cancel',
		} );
		await waitFor( () => expect( finish ).toBeDefined() );
		act( () => cancel.focus() );
		expect( cancel ).toHaveFocus();

		await act( async () =>
			finish(
				rollback( {
					id: 8,
					dryRun: true,
					status: 'completed',
					more: false,
					plan: {
						toDelete: 0,
						toRestore: 0,
						toBringBack: 0,
						kept: 1,
						gone: 0,
					},
				} )
			)
		);

		await waitFor( () =>
			expect(
				within( dialog ).getByText( 'Close', { selector: 'button' } )
			).toHaveFocus()
		);
	} );

	it( 'says the rollback keeps running when the dialog is closed', async () => {
		answer(
			rollbackRoutes( {
				'POST jobs/9/run': () => new Promise( () => {} ),
			} )
		);
		render( <JobsTab list={ ready( [ job() ] ) } /> );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Roll back Products' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		fireEvent.click(
			await within( dialog ).findByRole( 'button', {
				name: 'Roll back 3 entries',
			} )
		);

		expect(
			await within( dialog ).findByText(
				'You can close this. The rollback keeps running and shows in Jobs.'
			)
		).toBeInTheDocument();
		fireEvent.click(
			within( dialog ).getByText( 'Close', { selector: 'button' } )
		);
		await waitFor( () =>
			expect(
				screen.getByText( 'Products', { selector: '[data-job="1"]' } )
			).toHaveFocus()
		);
	} );

	it( 'announces a refusal and lets the rollback be tried again', async () => {
		let refused = true;
		const calls = answer(
			rollbackRoutes( {
				'POST jobs/1/rollback': ( request ) => {
					if ( request.data.dryRun ) {
						return Promise.resolve(
							rollback( {
								id: 8,
								dryRun: true,
								status: 'created',
							} )
						);
					}
					if ( refused ) {
						refused = false;
						return Promise.reject( {
							code: 'rest_internal',
							message: 'The database went away.',
						} );
					}
					return Promise.resolve(
						rollback( { id: 9, status: 'created' } )
					);
				},
			} )
		);
		render( <JobsTab list={ ready( [ job() ] ) } /> );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Roll back Products' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		const confirm = await within( dialog ).findByRole( 'button', {
			name: 'Roll back 3 entries',
		} );
		fireEvent.click( confirm );

		expect(
			await within( dialog ).findByRole( 'alert' )
		).toHaveTextContent( 'Products: The database went away.' );
		fireEvent.click(
			within( dialog ).getByRole( 'button', {
				name: 'Roll back 3 entries',
			} )
		);
		expect(
			await within( dialog ).findByText( 'Rollback finished.', {
				selector: 'p:not([role])',
			} )
		).toBeInTheDocument();
		expect(
			calls.filter( ( c ) => 'POST jobs/9/run' === c.key )
		).toHaveLength( 1 );
	} );

	it( 'shows rollbacks and rolled-back imports, and continues a paused rollback', async () => {
		const calls = answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'POST jobs/9/resume': rollback( { id: 9, status: 'running' } ),
			'POST jobs/9/run': rollback( {
				id: 9,
				status: 'completed',
				read: 7,
				more: false,
				plan: PLAN,
			} ),
		} );
		render(
			<JobsTab
				list={ ready( [
					rollback( {
						id: 9,
						status: 'paused',
						read: 2,
						plan: { ...PLAN, toDelete: 1, toRestore: 1 },
						counters: { reverted: 2 },
					} ),
					job( { rolledBackBy: 9 } ),
				] ) }
			/>
		);

		const table = screen.getByRole( 'table' );
		expect(
			within( table ).getByText( 'Rollback of Products' )
		).toBeInTheDocument();
		expect(
			within( table ).getByText( 'Rolling back' )
		).toBeInTheDocument();
		expect(
			within( table ).queryByText( 'Rolled back' )
		).not.toBeInTheDocument();
		expect( table ).toHaveTextContent( '2 of 7 entries' );
		expect( table ).toHaveTextContent( '1 deleted' );
		expect(
			within( table ).queryByRole( 'button', {
				name: 'Roll back Products',
			} )
		).not.toBeInTheDocument();
		expect(
			within( table ).queryByRole( 'button', {
				name: 'Cancel Rollback of Products',
			} )
		).not.toBeInTheDocument();

		fireEvent.click(
			within( table ).getByRole( 'button', {
				name: 'Continue the rollback: Rollback of Products',
			} )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Rolling back Products',
		} );
		expect(
			await within( dialog ).findByText( 'Rollback finished.', {
				selector: 'p:not([role])',
			} )
		).toBeInTheDocument();
		expect( calls.map( ( c ) => c.key ) ).toEqual(
			expect.arrayContaining( [
				'POST jobs/9/resume',
				'POST jobs/9/run',
			] )
		);
	} );

	it( 'shows a failed rollback on its import, with Continue', async () => {
		answer( {
			'GET jobs?dryRun=1': { items: [], hasMore: false, total: 0 },
			'POST jobs/9/resume': rollback( { id: 9, status: 'running' } ),
			'POST jobs/9/run': () => new Promise( () => {} ),
		} );
		render(
			<JobsTab
				list={ ready( [
					rollback( {
						id: 9,
						status: 'failed',
						error: {
							code: 'rollback_original_gone',
							message: 'Import 1 was deleted',
						},
					} ),
					job( { rolledBackBy: 9 } ),
				] ) }
			/>
		);

		const table = screen.getByRole( 'table' );
		expect(
			within( table ).getByText( 'Rollback failed' )
		).toBeInTheDocument();
		expect(
			within( table ).queryByText( 'Rolling back' )
		).not.toBeInTheDocument();
		fireEvent.click(
			within( table ).getByRole( 'button', {
				name: 'Continue rolling back Products',
			} )
		);
		expect(
			await screen.findByRole( 'dialog', {
				name: 'Rolling back Products',
			} )
		).toBeInTheDocument();
	} );

	it( 'says posts are deleted for good when the site has no Trash', async () => {
		window.fluxImporterImports = { trashOn: false };
		answer( rollbackRoutes() );
		render( <JobsTab list={ ready( [ job() ] ) } /> );
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Roll back Products' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		await within( dialog ).findByText(
			'A dry rollback found 7 entries. 3 will change.'
		);
		const tiles = within( dialog ).getByRole( 'list' );
		expect( tiles ).toHaveTextContent(
			'Created by this import. The Trash is turned off on this site, so posts are deleted for good, with images and files it stored.'
		);
		expect( tiles ).not.toHaveTextContent( 'Posts go to the Trash' );
		delete window.fluxImporterImports;
	} );

	it( 'names a one-off import and its rollback', async () => {
		answer( {} );
		render(
			<JobsTab
				list={ ready( [
					rollback( {
						id: 9,
						templateId: '',
						templateName: null,
						status: 'completed',
					} ),
					job( {
						templateId: '',
						templateName: null,
						rolledBackBy: 9,
					} ),
				] ) }
			/>
		);

		const table = screen.getByRole( 'table' );
		expect(
			await within( table ).findByText( 'Rollback of a one-off import' )
		).toBeInTheDocument();
		expect(
			within( table ).getByText( 'One-off import' )
		).toBeInTheDocument();
		expect( table ).not.toHaveTextContent( 'Deleted template' );
	} );

	it( 'translates the summary counts in the imports context', async () => {
		setLocaleData(
			{
				'imports\u0004%s failed': [
					'%s Import fehlgeschlagen',
					'%s Importe fehlgeschlagen',
				],
				'imports\u0004%s running': [
					'%s Import läuft',
					'%s Importe laufen',
				],
			},
			'flux-importer'
		);
		answer( {} );
		render(
			<JobsTab
				list={ ready( [
					job( { id: 1, status: 'failed' } ),
					job( { id: 2, status: 'running' } ),
				] ) }
			/>
		);
		const summary = document.querySelector( '.flux-imports-summary' );
		await waitFor( () =>
			expect( summary ).toHaveTextContent( '1 Import fehlgeschlagen' )
		);
		expect( summary ).toHaveTextContent( '1 Import läuft' );
		setLocaleData( {}, 'flux-importer' );
	} );

	it( 'has no axe violations with the summary open', async () => {
		answer( rollbackRoutes() );
		const { baseElement } = render(
			<JobsTab list={ ready( [ job( { scheduleId: 's1' } ) ] ) } />
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Roll back Products' } )
		);
		const dialog = await screen.findByRole( 'dialog' );
		await within( dialog ).findByRole( 'button', {
			name: 'Roll back 3 entries',
		} );

		expect( await axe( baseElement ) ).toHaveNoViolations();
	} );
} );
