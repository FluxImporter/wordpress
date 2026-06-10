jest.mock( '../shared/usePostTypes.js', () => ( {
	__esModule: true,
	usePostTypes: () => ( { postTypes: [], isLoading: false, error: null } ),
} ) );
jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: () => ( { taxonomies: [], isLoading: false, error: null } ),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { DestinationStep } from '../create-import/steps/DestinationStep.jsx';

function makeProps( overrides = {} ) {
	return {
		destinationType: '',
		postType: '',
		taxonomy: '',
		onDestinationTypeChange: jest.fn(),
		onPostTypeChange: jest.fn(),
		onTaxonomyChange: jest.fn(),
		...overrides,
	};
}

describe( 'DestinationStep', () => {
	it( 'renders three destination-type cards', () => {
		render( <DestinationStep { ...makeProps() } /> );
		expect( screen.getByText( /^post$/i ) ).toBeInTheDocument();
		expect( screen.getByText( /^user$/i ) ).toBeInTheDocument();
		expect( screen.getByText( /^term$/i ) ).toBeInTheDocument();
	} );

	it( 'fires onDestinationTypeChange when a card is clicked', () => {
		const onDestinationTypeChange = jest.fn();
		render(
			<DestinationStep { ...makeProps( { onDestinationTypeChange } ) } />
		);

		fireEvent.click( screen.getByText( /^post$/i ).closest( 'button' ) );
		expect( onDestinationTypeChange ).toHaveBeenCalledWith( 'post' );
	} );

	it( 'mounts the PostTypeSelector when destinationType is "post"', () => {
		render(
			<DestinationStep { ...makeProps( { destinationType: 'post' } ) } />
		);
		expect( screen.getByLabelText( /post type/i ) ).toBeInTheDocument();
		expect(
			screen.queryByLabelText( /taxonomy/i )
		).not.toBeInTheDocument();
	} );

	it( 'mounts the TaxonomySelector when destinationType is "term"', () => {
		render(
			<DestinationStep { ...makeProps( { destinationType: 'term' } ) } />
		);
		expect( screen.getByLabelText( /taxonomy/i ) ).toBeInTheDocument();
		expect(
			screen.queryByLabelText( /post type/i )
		).not.toBeInTheDocument();
	} );

	it( 'renders neither sub-selector when destinationType is "user"', () => {
		render(
			<DestinationStep { ...makeProps( { destinationType: 'user' } ) } />
		);
		expect(
			screen.queryByLabelText( /post type/i )
		).not.toBeInTheDocument();
		expect(
			screen.queryByLabelText( /taxonomy/i )
		).not.toBeInTheDocument();
	} );
} );
