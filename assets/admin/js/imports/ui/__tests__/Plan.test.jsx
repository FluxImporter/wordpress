jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import { render, screen } from '@testing-library/react';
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

	it( 'leaves what is not text as it is', () => {
		expect( readableContent( null ) ).toBeNull();
		expect( readableContent( 'plain' ) ).toBe( 'plain' );
	} );
} );
