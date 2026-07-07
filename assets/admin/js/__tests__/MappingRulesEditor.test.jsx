jest.mock( '../shared/useTaxonomies.js', () => ( {
	__esModule: true,
	useTaxonomies: () => ( {
		taxonomies: [],
		isLoading: false,
		error: null,
	} ),
} ) );

import { render, screen, fireEvent } from '@testing-library/react';
import { MappingRulesEditor } from '../create-import/components/MappingRulesEditor.jsx';

describe( 'MappingRulesEditor', () => {
	it( 'renders one row per rule', () => {
		render(
			<MappingRulesEditor
				rules={ [
					{
						id: 'r-1',
						source: 'title',
						destination: 'post_title',
						transform: '',
					},
					{
						id: 'r-2',
						source: 'body',
						destination: 'post_content',
						transform: '',
					},
				] }
				fields={ [ 'title', 'body' ] }
				transforms={ [] }
				entityType="post"
				postType="post"
				onChange={ () => {} }
			/>
		);
		expect( screen.getAllByLabelText( /source field/i ) ).toHaveLength( 2 );
	} );

	it( 'Add mapping appends a blank rule', () => {
		const onChange = jest.fn();
		render(
			<MappingRulesEditor
				rules={ [
					{
						id: 'r-1',
						source: 'title',
						destination: 'post_title',
						transform: '',
					},
				] }
				fields={ [ 'title' ] }
				transforms={ [] }
				entityType="post"
				postType="post"
				onChange={ onChange }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^add mapping$/i } )
		);
		expect( onChange ).toHaveBeenCalledTimes( 1 );
		const nextRules = onChange.mock.calls[ 0 ][ 0 ];
		expect( nextRules ).toHaveLength( 2 );
		expect( nextRules[ 0 ] ).toEqual( {
			id: 'r-1',
			source: 'title',
			destination: 'post_title',
			transform: '',
		} );
		expect( nextRules[ 1 ].source ).toBe( '' );
		expect( nextRules[ 1 ].destination ).toBe( '' );
		expect( nextRules[ 1 ].transform ).toBe( '' );
		expect( typeof nextRules[ 1 ].id ).toBe( 'string' );
		expect( nextRules[ 1 ].id ).not.toBe( 'r-1' );
	} );

	it( 'editing a row fires onChange with the patched array', () => {
		const onChange = jest.fn();
		render(
			<MappingRulesEditor
				rules={ [
					{
						id: 'r-1',
						source: 'title',
						destination: 'post_title',
						transform: '',
					},
				] }
				fields={ [ 'title', 'body' ] }
				transforms={ [] }
				entityType="post"
				postType="post"
				onChange={ onChange }
			/>
		);
		fireEvent.change( screen.getByLabelText( /source field/i ), {
			target: { value: 'body' },
		} );
		expect( onChange ).toHaveBeenCalledWith( [
			{
				id: 'r-1',
				source: 'body',
				destination: 'post_title',
				transform: '',
			},
		] );
	} );

	it( 'Remove drops the row at that index', () => {
		const onChange = jest.fn();
		render(
			<MappingRulesEditor
				rules={ [
					{
						id: 'r-1',
						source: 'title',
						destination: 'post_title',
						transform: '',
					},
					{
						id: 'r-2',
						source: 'body',
						destination: 'post_content',
						transform: '',
					},
				] }
				fields={ [ 'title', 'body' ] }
				transforms={ [] }
				entityType="post"
				postType="post"
				onChange={ onChange }
			/>
		);
		const buttons = screen.getAllByRole( 'button', {
			name: /^remove mapping$/i,
		} );
		fireEvent.click( buttons[ 0 ] );
		expect( onChange ).toHaveBeenCalledWith( [
			{
				id: 'r-2',
				source: 'body',
				destination: 'post_content',
				transform: '',
			},
		] );
	} );

	it( 'auto-renders one blank row when rules is empty', () => {
		render(
			<MappingRulesEditor
				rules={ [] }
				fields={ [] }
				transforms={ [] }
				entityType="post"
				postType="post"
				onChange={ () => {} }
			/>
		);
		expect( screen.getAllByLabelText( /source field/i ) ).toHaveLength( 1 );
	} );
} );
