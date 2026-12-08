import { fireEvent, render, screen, within } from '@testing-library/react';
import { GeneralTab } from '../settings/components/GeneralTab.jsx';

const DRAFT = {
	general: { chunk_size: 50 },
};

describe( 'GeneralTab', () => {
	it( 'renders the chunk size from the draft', () => {
		render(
			<GeneralTab
				draft={ DRAFT }
				fieldErrors={ {} }
				onChange={ () => {} }
			/>
		);
		expect( screen.getByLabelText( 'Chunk size' ) ).toHaveValue( 50 );
		// Reconciliation went with the importer runs.
		expect( screen.queryByRole( 'checkbox' ) ).not.toBeInTheDocument();
	} );

	it( 'reports changes with section and name', () => {
		const onChange = jest.fn();
		render(
			<GeneralTab
				draft={ DRAFT }
				fieldErrors={ {} }
				onChange={ onChange }
			/>
		);

		fireEvent.change( screen.getByLabelText( 'Chunk size' ), {
			target: { value: '2' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'general', 'chunk_size', '2' );
	} );

	it( 'shows an inline error under the field it names', () => {
		render(
			<GeneralTab
				draft={ DRAFT }
				fieldErrors={ { 'general.chunk_size': 'range' } }
				onChange={ () => {} }
			/>
		);
		expect(
			screen.getAllByText( 'This value is out of range.' ).length
		).toBeGreaterThan( 0 );
	} );

	it( 'renders an empty draft without crashing', () => {
		render(
			<GeneralTab draft={ {} } fieldErrors={ {} } onChange={ () => {} } />
		);
		expect( screen.getByLabelText( 'Chunk size' ) ).toHaveValue( null );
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

		it( 'shows nothing for the column without post types', () => {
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
		} );
	} );
} );
