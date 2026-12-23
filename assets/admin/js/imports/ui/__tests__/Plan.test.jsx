jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { Plan, readableContent } from '../Plan.jsx';

const LAYOUT =
	'<!-- wp:heading --><h2 class="wp-block-heading">Lamp &amp; shade</h2><!-- /wp:heading -->\n' +
	'<!-- wp:paragraph --><p>12&nbsp;€</p><!-- /wp:paragraph -->\n' +
	'<!-- wp:buttons --><div class="wp-block-buttons"><!-- wp:button --><div class="wp-block-button"><a class="wp-block-button__link">Buy</a></div><!-- /wp:button --></div><!-- /wp:buttons -->';

describe( 'Plan', () => {
	it( 'reads post content as text, not block markup', async () => {
		apiFetch.mockResolvedValue( {
			items: [
				{
					seq: 0,
					sourceKey: 'A1',
					action: 'create',
					status: 'created',
					changes: [
						{ field: 'post_content', before: null, after: LAYOUT },
						{
							field: 'post_excerpt',
							before: null,
							after: '<b>kept</b>',
						},
					],
				},
			],
			hasMore: false,
			total: 1,
		} );
		render(
			<Plan
				job={ {
					id: 4,
					status: 'completed',
					read: 1,
					counters: { created: 1 },
				} }
				name="Products"
			/>
		);

		expect(
			await screen.findByText( 'post_content: — → Lamp & shade 12 € Buy' )
		).toBeInTheDocument();
		expect( document.body ).not.toHaveTextContent( 'wp:heading' );
		// Only the post's content is read as markup; other fields show what they hold.
		expect(
			screen.getByText( 'post_excerpt: — → <b>kept</b>' )
		).toBeInTheDocument();
	} );

	it( 'shows child rows under their parent in Preview', async () => {
		apiFetch.mockResolvedValue( {
			items: [
				{
					seq: 0,
					sourceKey: 'C-101',
					action: 'create',
					status: 'planned',
					changes: [],
				},
				{
					seq: 1,
					sourceKey: 'C-101-1',
					action: 'create',
					status: 'planned',
					changes: [],
					childMap: 'sessions',
					parentKey: 'C-101',
				},
				{
					seq: 2,
					sourceKey: 'C-101-2',
					action: 'create',
					status: 'planned',
					changes: [],
					childMap: 'sessions',
					parentKey: 'C-101',
				},
				{
					seq: 1024,
					sourceKey: 'C-102',
					action: 'create',
					status: 'planned',
					changes: [],
				},
			],
			hasMore: false,
			total: 4,
		} );
		render(
			<Plan
				job={ {
					id: 4,
					status: 'completed',
					read: 2,
					childSlots: 1024,
					counters: { created: 2, childrenCreated: 2 },
				} }
				name="Courses"
			/>
		);

		expect( await screen.findByText( 'C-101-1' ) ).toBeInTheDocument();
		const rows = screen.getAllByRole( 'row' ).slice( 1 );
		expect(
			rows.map( ( r ) =>
				r.className.includes( 'flux-imports-plan__child' )
			)
		).toEqual( [ false, true, true, false ] );
		expect( rows[ 1 ] ).toHaveTextContent( 'sessions of C-101' );
		// A record's number counts records, not the slots its children take.
		expect( rows[ 3 ] ).toHaveTextContent( 'Record 2' );
		expect( document.body ).toHaveTextContent( '2 children to create' );
	} );

	it( 'numbers no row past the records read', async () => {
		apiFetch.mockResolvedValue( {
			items: [
				{
					seq: 0,
					sourceKey: 'C-101',
					action: 'unchanged',
					status: 'unchanged',
					changes: [],
				},
				{
					seq: 3145727,
					sourceKey: 'C-102',
					action: 'trash',
					status: 'planned',
					changes: [],
				},
			],
			hasMore: false,
			total: 2,
		} );
		render(
			<Plan
				job={ {
					id: 4,
					status: 'completed',
					read: 1,
					childSlots: 1024,
					counters: { unchanged: 1, removed: 1 },
				} }
				name="Courses"
			/>
		);

		expect( await screen.findByText( 'C-102' ) ).toBeInTheDocument();
		const rows = screen.getAllByRole( 'row' ).slice( 1 );
		expect( rows[ 0 ] ).toHaveTextContent( 'Record 1' );
		expect( rows[ 1 ] ).not.toHaveTextContent( 'Record' );
	} );

	it( 'names the published date in words', async () => {
		apiFetch.mockResolvedValue( {
			items: [
				{
					seq: 0,
					sourceKey: 'A1',
					action: 'update',
					status: 'planned',
					changes: [
						{
							field: 'publishedAt',
							before: '2024-03-01T09:30:00.000Z',
							after: '2024-04-02T08:00:00.000Z',
						},
					],
					warnings: [],
				},
				{
					seq: 1,
					sourceKey: 'A2',
					action: null,
					status: 'failed',
					errors: [
						{
							field: 'publishedAt',
							code: 'published_in_future',
							message:
								'The published date is in the future; use publishAt to schedule',
						},
					],
				},
				{
					seq: 2,
					sourceKey: 'A3',
					action: 'unchanged',
					status: 'planned',
					changes: [],
					warnings: [
						{
							field: 'publishedAt',
							code: 'published_date_scheduled',
							message:
								'The entry is scheduled, so its date was left as it is',
						},
					],
				},
			],
			hasMore: false,
			total: 3,
		} );
		render(
			<Plan
				job={ {
					id: 4,
					status: 'completed',
					read: 3,
					counters: { updated: 1, failed: 1, unchanged: 1 },
				} }
				name="Posts"
			/>
		);

		expect(
			await screen.findByText(
				'Published date: 2024-03-01T09:30:00.000Z → 2024-04-02T08:00:00.000Z'
			)
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'Published date: The published date is in the future; use publishAt to schedule'
			)
		).toBeInTheDocument();
		expect(
			screen.getByText(
				'Published date: The entry is scheduled, so its date was left as it is'
			)
		).toBeInTheDocument();
	} );

	it( 'says No changes when every record is unchanged', async () => {
		apiFetch.mockResolvedValue( { items: [], hasMore: false, total: 0 } );
		render(
			<Plan
				job={ {
					id: 5,
					status: 'completed',
					read: 3,
					counters: { unchanged: 3 },
				} }
				name="Products"
			/>
		);

		expect( await screen.findByText( 'No changes' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'unchanged', { exact: false } )
		).toBeInTheDocument();
	} );

	it( 'counts a locked record and lets the list show only those (Task 24d)', async () => {
		apiFetch.mockResolvedValue( {
			items: [
				{
					seq: 0,
					sourceKey: 'L1',
					action: 'update',
					status: 'locked',
					errors: [
						{
							code: 'locked',
							message:
								'Not imported: the entry is being edited (locked)',
						},
					],
				},
			],
			hasMore: false,
			total: 1,
		} );
		render(
			<Plan
				job={ {
					id: 6,
					status: 'completed',
					read: 2,
					counters: { updated: 1, locked: 1 },
				} }
				name="Products"
			/>
		);

		expect(
			await screen.findByText(
				'Not imported: the entry is being edited (locked)'
			)
		).toBeInTheDocument();
		const tiles = document.querySelector( '.flux-imports-plan__tiles' );
		expect( tiles ).toHaveTextContent( '1 to update' );
		expect( tiles ).toHaveTextContent( '1 locked' );
		const show = screen.getByLabelText( 'Show records' );
		expect( [ ...show.options ].map( ( o ) => o.textContent ) ).toEqual( [
			'All',
			'Will change',
			'Failed',
			'Conflicts',
			'Locked',
			'Filtered out',
		] );
		fireEvent.change( show, { target: { value: 'locked' } } );
		await waitFor( () =>
			expect( apiFetch ).toHaveBeenLastCalledWith( {
				path: expect.stringContaining( 'status=locked' ),
			} )
		);
	} );

	it( 'leaves what is not text as it is', () => {
		expect( readableContent( null ) ).toBeNull();
		expect( readableContent( 'plain' ) ).toBe( 'plain' );
	} );
} );
