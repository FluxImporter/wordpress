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

function open( schedule = null, template = TEMPLATE ) {
	const onSaved = jest.fn();
	const onClose = jest.fn();
	const onTriggerChange = jest.fn();
	render(
		<ScheduleDialog
			schedule={ schedule }
			templates={ ready( [ template ] ) }
			sources={ ready( [ SOURCE ] ) }
			goTo={ jest.fn() }
			onClose={ onClose }
			onSaved={ onSaved }
			onTriggerChange={ onTriggerChange }
		/>
	);
	return { onSaved, onClose, onTriggerChange };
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

	describe( 'webhook trigger', () => {
		const URL =
			'https://example.test/wp-json/flux-importer/v1/schedules/trigger?id=a1';
		const TOKEN = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJ0123456';
		let writeText;

		beforeEach( () => {
			writeText = jest.fn( () => Promise.resolve() );
			Object.defineProperty( window.navigator, 'clipboard', {
				value: { writeText },
				configurable: true,
			} );
			apiFetch.mockImplementation( ( { method } ) =>
				Promise.resolve(
					'DELETE' === method
						? { revoked: true }
						: { token: TOKEN, url: URL }
				)
			);
		} );

		it( 'offers no token for a schedule that imports users, and says why', () => {
			open( stored(), { ...TEMPLATE, target: { entity: 'user' } } );

			expect(
				screen.getByText(
					"A webhook can't start a schedule that imports users. Use Run now instead."
				)
			).toBeInTheDocument();
			expect(
				screen.queryByRole( 'button', {
					name: 'Create a trigger token',
				} )
			).toBeNull();
			expect(
				screen.queryByRole( 'button', { name: 'Revoke the token' } )
			).toBeNull();
		} );

		it( 'only revokes a token a user schedule already has', async () => {
			open( stored( { trigger: true, triggerUrl: URL } ), {
				...TEMPLATE,
				target: { entity: 'user' },
			} );

			expect( screen.queryByLabelText( 'Trigger URL' ) ).toBeNull();
			expect(
				screen.queryByRole( 'button', { name: 'Rotate the token' } )
			).toBeNull();
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Revoke the token' } )
			);
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Yes, revoke it' } )
			);
			await waitFor( () =>
				expect(
					screen.queryByRole( 'button', { name: 'Revoke the token' } )
				).toBeNull()
			);
			expect( apiFetch.mock.calls[ 0 ][ 0 ] ).toMatchObject( {
				path: '/flux-importer/v1/schedules/a1/trigger-token',
				method: 'DELETE',
			} );
		} );

		it( 'has no trigger section before the schedule is saved', () => {
			open();
			expect( screen.queryByText( 'Webhook trigger' ) ).toBeNull();
			expect(
				screen.queryByRole( 'button', {
					name: 'Create a trigger token',
				} )
			).toBeNull();
		} );

		it( 'creates a token, shows the URL and the token once, and focuses the token', async () => {
			const { onTriggerChange } = open( stored() );
			expect(
				screen.getByText( 'No webhook can start this schedule yet.' )
			).toBeInTheDocument();
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Create a trigger token' } )
			);
			const token = await screen.findByLabelText( 'Trigger token' );
			expect( apiFetch.mock.calls[ 0 ][ 0 ] ).toMatchObject( {
				path: '/flux-importer/v1/schedules/a1/trigger-token',
				method: 'POST',
			} );
			expect( token ).toHaveValue( TOKEN );
			expect( token ).toHaveAttribute( 'readonly' );
			await waitFor( () => expect( token ).toHaveFocus() );
			expect( screen.getByLabelText( 'Trigger URL' ) ).toHaveValue( URL );
			expect(
				screen.getByText( "Copy it now: it's shown only once." )
			).toBeInTheDocument();
			expect( onTriggerChange ).toHaveBeenCalled();
		} );

		it( 'shows the URL but no token when reopened, and copies the URL', async () => {
			open( stored( { trigger: true, triggerUrl: URL } ) );
			expect( screen.queryByLabelText( 'Trigger token' ) ).toBeNull();
			expect(
				screen.getByText(
					'A token is set. It was shown once, when it was made; rotate it to get a new one.'
				)
			).toBeInTheDocument();
			expect( screen.getByLabelText( 'Trigger URL' ) ).toHaveValue( URL );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Copy the URL' } )
			);
			expect( await screen.findByText( 'URL copied.' ) ).toHaveAttribute(
				'role',
				'status'
			);
			expect( writeText ).toHaveBeenCalledWith( URL );
		} );

		it( 'copies the token, and says so when copying fails', async () => {
			open( stored( { trigger: true, triggerUrl: URL } ) );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Rotate the token' } )
			);
			await screen.findByLabelText( 'Trigger token' );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Copy the token' } )
			);
			expect(
				await screen.findByText( 'Token copied.' )
			).toBeInTheDocument();
			expect( writeText ).toHaveBeenCalledWith( TOKEN );
			writeText.mockImplementation( () => Promise.reject( new Error() ) );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Copy the token' } )
			);
			expect(
				await screen.findByText(
					"Couldn't copy. Select the text and copy it yourself."
				)
			).toBeInTheDocument();
		} );

		it( 'revokes the token only after a confirmation, then focuses Create', async () => {
			const { onTriggerChange } = open(
				stored( { trigger: true, triggerUrl: URL } )
			);
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Revoke the token' } )
			);
			expect(
				screen.getByText(
					'Revoke the token? The service that uses it gets 401 from now on.'
				)
			).toBeInTheDocument();
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Keep the token' } )
			);
			expect( apiFetch ).not.toHaveBeenCalled();
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Revoke the token' } )
			);
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Yes, revoke it' } )
			);
			const create = await screen.findByRole( 'button', {
				name: 'Create a trigger token',
			} );
			expect( apiFetch.mock.calls[ 0 ][ 0 ] ).toMatchObject( {
				path: '/flux-importer/v1/schedules/a1/trigger-token',
				method: 'DELETE',
			} );
			await waitFor( () => expect( create ).toHaveFocus() );
			expect( screen.queryByLabelText( 'Trigger URL' ) ).toBeNull();
			expect( onTriggerChange ).toHaveBeenCalled();
		} );

		it( 'shows a refusal and keeps the state', async () => {
			apiFetch.mockImplementation( () =>
				Promise.reject( {
					code: 'schedule_not_found',
					message: 'Schedule not found',
				} )
			);
			open( stored() );
			fireEvent.click(
				screen.getByRole( 'button', { name: 'Create a trigger token' } )
			);
			expect(
				await screen.findByText( 'Schedule not found', {
					selector: '.components-notice__content',
				} )
			).toBeInTheDocument();
			expect(
				screen.getByText( 'No webhook can start this schedule yet.' )
			).toBeInTheDocument();
		} );
	} );
} );

describe( 'ScheduleDialog: the WordPress publish warning', () => {
	// connectors.md §2.18.5 (D43): the same warning the server adds to each run of the schedule.
	const WARNING =
		"This job publishes WordPress posts. Posts that are private, protected or drafts at the source, now or later, can be published here. Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map the status to draft).";
	const POSTS = {
		id: 't1',
		name: 'Blog posts',
		revision: 3,
		target: { entity: 'post', postType: 'post' },
		postStatus: {
			type: 'text',
			expr: "protected = true or status = 'future' ? 'draft' : status",
		},
		publishAt: false,
		missing: { action: 'unpublish', maxPercent: 25 },
		publishWarning: { filterInserted: true, dismissed: false },
		filter: "status = 'publish' and protected = false",
	};
	const BLOG = { id: 's1', name: 'Blog', kind: 'wordpress' };

	function show( template, source = BLOG ) {
		render(
			<ScheduleDialog
				schedule={ null }
				templates={ ready( [ template ] ) }
				sources={ ready( [ source ] ) }
				goTo={ jest.fn() }
				onClose={ jest.fn() }
				onSaved={ jest.fn() }
				onTriggerChange={ jest.fn() }
			/>
		);
		fillNew();
	}

	it( 'is quiet while the template carries the guard, and warns once missing is off', () => {
		show( POSTS );
		expect( screen.queryByText( WARNING ) ).toBeNull();

		fireEvent.change(
			screen.getByLabelText( 'Entries missing from the feed' ),
			{ target: { value: 'off' } }
		);

		expect( screen.getByText( WARNING ) ).toBeInTheDocument();
	} );

	it( 'warns for an unguarded template that publishes, unless it was dismissed', () => {
		const unguarded = {
			...POSTS,
			missing: null,
			publishWarning: { filterInserted: false, dismissed: false },
		};
		show( unguarded );
		expect( screen.getByText( WARNING ) ).toBeInTheDocument();
	} );

	it( 'says nothing for a dismissed template', () => {
		show( {
			...POSTS,
			missing: null,
			publishWarning: { filterInserted: false, dismissed: true },
		} );
		expect( screen.queryByText( WARNING ) ).toBeNull();
	} );

	it( 'says nothing when the status mapping writes drafts', () => {
		show( {
			...POSTS,
			missing: null,
			postStatus: { type: 'text', expr: "'draft'" },
		} );
		expect( screen.queryByText( WARNING ) ).toBeNull();
	} );

	it( 'says nothing for a source of another kind', () => {
		show( { ...POSTS, missing: null }, { id: 's1', name: 'Feed' } );
		expect( screen.queryByText( WARNING ) ).toBeNull();
	} );

	it( 'warns in a store resource’s words, guarded only by its own filter (D50)', () => {
		const ARTICLES =
			"This job publishes Shopify articles. Articles that are hidden at the source, now or later, can be published here. Use the wizard's filter and unpublish rule, or keep publish off (on WordPress, map the status to draft).";
		const journal = {
			id: 's1',
			name: 'Journal',
			kind: 'shopify',
			config: { resource: 'articles' },
		};
		// The template's inserted filter is the WordPress one, not the articles' guard.
		show( POSTS, journal );
		expect( screen.getByText( ARTICLES ) ).toBeInTheDocument();
		expect( screen.queryByText( WARNING ) ).toBeNull();
	} );

	it( 'is quiet for a store resource guarded by its own filter, and for collections', () => {
		show(
			{ ...POSTS, filter: '(blog = 1) and isPublished = true' },
			{
				id: 's1',
				name: 'Journal',
				kind: 'shopify',
				config: { resource: 'articles' },
			}
		);
		expect( screen.queryByText( /This job publishes/ ) ).toBeNull();
	} );

	it( 'says nothing for Shopify collections', () => {
		show(
			{ ...POSTS, missing: null },
			{
				id: 's1',
				name: 'Lists',
				kind: 'shopify',
				config: { resource: 'collections' },
			}
		);
		expect( screen.queryByText( /This job publishes/ ) ).toBeNull();
	} );

	it( 'warns for a source set to read drafts, which no filter guards (D72)', () => {
		const SANITY =
			'This job publishes Sanity documents read with drafts. Drafts and unpublished changes at the source can be published here. Keep publish off, or read published documents only.';
		const studio = ( perspective ) => ( {
			id: 's1',
			name: 'Studio',
			kind: 'sanity',
			config: { perspective },
		} );
		// The template carries the WordPress guard, recorded as inserted: no guard for a draft mode.
		show( { ...POSTS, postStatus: null }, studio( 'drafts' ) );
		expect( screen.getByText( SANITY ) ).toBeInTheDocument();

		fireEvent.click(
			screen.getByRole( 'radio', { name: 'Save them as drafts' } )
		);
		expect( screen.queryByText( SANITY ) ).toBeNull();
	} );

	it( 'says nothing for a source reading published content only', () => {
		show(
			{ ...POSTS, missing: null, postStatus: null },
			{
				id: 's1',
				name: 'Studio',
				kind: 'sanity',
				config: { perspective: 'published' },
			}
		);
		expect( screen.queryByText( /This job publishes/ ) ).toBeNull();
	} );

	it( 'follows the job option when the template maps no status', () => {
		show( { ...POSTS, missing: null, postStatus: null } );
		expect( screen.getByText( WARNING ) ).toBeInTheDocument();

		fireEvent.click(
			screen.getByRole( 'radio', { name: 'Save them as drafts' } )
		);

		expect( screen.queryByText( WARNING ) ).toBeNull();
	} );
} );
