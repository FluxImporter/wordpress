jest.mock( '../shared/usePostTypes.js', () => ( {
	__esModule: true,
	usePostTypes: jest.fn(),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { usePostTypes } from '../shared/usePostTypes.js';
import { PostTypeSelector } from '../create-import/components/PostTypeSelector.jsx';

describe( 'PostTypeSelector', () => {
	beforeEach( () => {
		usePostTypes.mockReset();
	} );

	it( 'shows a disabled loading option while fetching', () => {
		usePostTypes.mockReturnValue( {
			postTypes: [],
			isLoading: true,
			error: null,
		} );
		render( <PostTypeSelector value="" onChange={ jest.fn() } /> );
		const select = screen.getByRole( 'combobox' );
		expect( select ).toBeDisabled();
		expect( screen.getByText( /loading/i ) ).toBeInTheDocument();
	} );

	it( 'renders options from the hook after load', () => {
		usePostTypes.mockReturnValue( {
			postTypes: [
				{ slug: 'post', label: 'Posts', hierarchical: false },
				{ slug: 'page', label: 'Pages', hierarchical: true },
			],
			isLoading: false,
			error: null,
		} );
		render( <PostTypeSelector value="" onChange={ jest.fn() } /> );
		expect( screen.getByRole( 'combobox' ) ).toBeEnabled();
		expect(
			screen.getByRole( 'option', { name: 'Posts' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'option', { name: 'Pages' } )
		).toBeInTheDocument();
	} );

	it( 'fires onChange with the selected slug', () => {
		usePostTypes.mockReturnValue( {
			postTypes: [
				{ slug: 'post', label: 'Posts', hierarchical: false },
				{ slug: 'page', label: 'Pages', hierarchical: true },
			],
			isLoading: false,
			error: null,
		} );
		const onChange = jest.fn();
		render( <PostTypeSelector value="" onChange={ onChange } /> );

		fireEvent.change( screen.getByRole( 'combobox' ), {
			target: { value: 'page' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'page' );
	} );

	it( 'renders an error message when the hook reports an error', () => {
		usePostTypes.mockReturnValue( {
			postTypes: [],
			isLoading: false,
			error: { code: 'fail', message: 'nope', status: 500 },
		} );
		render( <PostTypeSelector value="" onChange={ jest.fn() } /> );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /nope/i );
	} );
} );
