jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: () => ( {
		taxonomies: [ { slug: 'category', label: 'Categories' } ],
		isLoading: false,
		error: null,
	} ),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { MappingRuleRow } from '../create-import/components/MappingRuleRow.jsx';

const baseRule = {
	id: 'r-1',
	source: 'title',
	destination: 'post_title',
	transform: '',
};

describe( 'MappingRuleRow', () => {
	it( 'renders the source picker with fields', () => {
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim' ] }
				entityType="post"
				postType="post"
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		expect( screen.getByLabelText( /source field/i ) ).toHaveValue(
			'title'
		);
	} );

	it( 'changing source fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim' ] }
				entityType="post"
				postType="post"
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /source field/i ), {
			target: { value: 'id' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			id: 'r-1',
			source: 'id',
			destination: 'post_title',
			transform: '',
		} );
	} );

	it( 'changing destination fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim' ] }
				entityType="post"
				postType="post"
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /core field/i ), {
			target: { value: 'post_content' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			id: 'r-1',
			source: 'title',
			destination: 'post_content',
			transform: '',
		} );
	} );

	it( 'transform <select> renders options with a "no transform" default', () => {
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim', 'lowercase' ] }
				entityType="post"
				postType="post"
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		const select = screen.getByLabelText( /transform/i );
		const options = Array.from( select.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toEqual( [ '', 'trim', 'lowercase' ] );
	} );

	it( 'changing transform fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim', 'lowercase' ] }
				entityType="post"
				postType="post"
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /transform/i ), {
			target: { value: 'trim' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			id: 'r-1',
			source: 'title',
			destination: 'post_title',
			transform: 'trim',
		} );
	} );

	it( 'Remove button fires onRemove', () => {
		const onRemove = jest.fn();
		render(
			<MappingRuleRow
				rule={ baseRule }
				fields={ [ 'id', 'title' ] }
				transforms={ [ 'trim' ] }
				entityType="post"
				postType="post"
				onChange={ () => {} }
				onRemove={ onRemove }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^remove mapping$/i } )
		);
		expect( onRemove ).toHaveBeenCalled();
	} );
} );
