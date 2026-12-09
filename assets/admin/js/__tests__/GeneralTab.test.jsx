import { fireEvent, render, screen, within } from '@testing-library/react';
import { GeneralTab } from '../settings/components/GeneralTab.jsx';

const DRAFT = {
	general: { chunk_size: 50 },
};

describe( 'GeneralTab', () => {
	it( 'offers no chunk size (Task 24d)', () => {
		render(
			<GeneralTab
				draft={ DRAFT }
				postTypes={ [ { name: 'post', label: 'Posts' } ] }
				fieldErrors={ {} }
				onChange={ () => {} }
			/>
		);
		// Steps are bounded by time, so a record count would do nothing.
		expect(
			screen.queryByLabelText( 'Chunk size' )
		).not.toBeInTheDocument();
		expect(
			screen.queryByText( /Records processed per request/ )
		).not.toBeInTheDocument();
	} );

	it( 'renders an empty draft without crashing', () => {
		render(
			<GeneralTab draft={ {} } fieldErrors={ {} } onChange={ () => {} } />
		);
		expect(
			screen.getByText(
				'No post type has a list that can show a Last import column.'
			)
		).toBeInTheDocument();
	} );

	describe( 'the Last import column (WordPress Task 31)', () => {
		const TYPES = [
			{ name: 'post', label: 'Posts' },
			{ name: 'page', label: 'Pages' },
			{ name: 'book', label: 'Books <b>' },
		];

		it( 'offers one checkbox per post type, ticked as the draft says', () => {
			render(
				<GeneralTab
					draft={ {
						general: {
							chunk_size: 50,
							last_import_columns: [ 'page' ],
						},
					} }
					postTypes={ TYPES }
					fieldErrors={ {} }
					onChange={ () => {} }
				/>
			);
			const group = screen.getByRole( 'group', {
				name: 'Show a Last import column',
			} );
			expect(
				within( group ).getByRole( 'checkbox', { name: 'Posts' } )
			).not.toBeChecked();
			expect(
				within( group ).getByRole( 'checkbox', { name: 'Pages' } )
			).toBeChecked();
			// A label is text, never markup.
			expect(
				within( group ).getByRole( 'checkbox', { name: 'Books <b>' } )
			).toBeInTheDocument();
		} );

		it( 'reports the list of post types with the column', () => {
			const onChange = jest.fn();
			render(
				<GeneralTab
					draft={ {
						general: {
							chunk_size: 50,
							last_import_columns: [ 'page' ],
						},
					} }
					postTypes={ TYPES }
					fieldErrors={ {} }
					onChange={ onChange }
				/>
			);
			fireEvent.click(
				screen.getByRole( 'checkbox', { name: 'Books <b>' } )
			);
			expect( onChange ).toHaveBeenLastCalledWith(
				'general',
				'last_import_columns',
				[ 'page', 'book' ]
			);
			fireEvent.click(
				screen.getByRole( 'checkbox', { name: 'Pages' } )
			);
			expect( onChange ).toHaveBeenLastCalledWith(
				'general',
				'last_import_columns',
				[]
			);
		} );

		it( 'says so, with no checkboxes, without post types', () => {
			render(
				<GeneralTab
					draft={ DRAFT }
					fieldErrors={ {} }
					onChange={ () => {} }
				/>
			);
			expect(
				screen.queryByRole( 'group', {
					name: 'Show a Last import column',
				} )
			).not.toBeInTheDocument();
			expect( screen.queryByRole( 'checkbox' ) ).not.toBeInTheDocument();
		} );

		it( 'shows an inline error under the list', () => {
			render(
				<GeneralTab
					draft={ DRAFT }
					postTypes={ TYPES }
					fieldErrors={ { 'general.last_import_columns': 'invalid' } }
					onChange={ () => {} }
				/>
			);
			expect(
				screen.getAllByText( 'Enter a valid value.' ).length
			).toBeGreaterThan( 0 );
		} );
	} );
} );
