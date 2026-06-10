jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: jest.fn(),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { useTaxonomies } from '../shared/useTaxonomies.js';
import { TaxonomySelector } from '../create-import/components/TaxonomySelector.jsx';

describe( 'TaxonomySelector', () => {
	beforeEach( () => {
		useTaxonomies.mockReset();
	} );

	it( 'shows a disabled loading option while fetching', () => {
		useTaxonomies.mockReturnValue( {
			taxonomies: [],
			isLoading: true,
			error: null,
		} );
		render( <TaxonomySelector value="" onChange={ jest.fn() } /> );
		const select = screen.getByRole( 'combobox' );
		expect( select ).toBeDisabled();
		expect( screen.getByText( /loading/i ) ).toBeInTheDocument();
	} );

	it( 'renders options from the hook after load', () => {
		useTaxonomies.mockReturnValue( {
			taxonomies: [
				{
					slug: 'category',
					label: 'Categories',
					hierarchical: true,
					post_types: [ 'post' ],
				},
				{
					slug: 'post_tag',
					label: 'Tags',
					hierarchical: false,
					post_types: [ 'post' ],
				},
			],
			isLoading: false,
			error: null,
		} );
		render( <TaxonomySelector value="" onChange={ jest.fn() } /> );
		expect( screen.getByRole( 'combobox' ) ).toBeEnabled();
		expect(
			screen.getByRole( 'option', { name: 'Categories' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'option', { name: 'Tags' } )
		).toBeInTheDocument();
	} );

	it( 'fires onChange with the selected slug', () => {
		useTaxonomies.mockReturnValue( {
			taxonomies: [
				{
					slug: 'category',
					label: 'Categories',
					hierarchical: true,
					post_types: [ 'post' ],
				},
			],
			isLoading: false,
			error: null,
		} );
		const onChange = jest.fn();
		render( <TaxonomySelector value="" onChange={ onChange } /> );

		fireEvent.change( screen.getByRole( 'combobox' ), {
			target: { value: 'category' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'category' );
	} );

	it( 'renders an error message when the hook reports an error', () => {
		useTaxonomies.mockReturnValue( {
			taxonomies: [],
			isLoading: false,
			error: { code: 'fail', message: 'nope', status: 500 },
		} );
		render( <TaxonomySelector value="" onChange={ jest.fn() } /> );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /nope/i );
	} );
} );
