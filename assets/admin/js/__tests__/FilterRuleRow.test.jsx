import { render, screen, fireEvent } from '@testing-library/react';
import { FilterRuleRow } from '../create-import/components/FilterRuleRow.jsx';

const baseRule = { field: 'status', operator: 'equals', value: 'published' };

describe( 'FilterRuleRow', () => {
	it( 'renders inputs prefilled from value', () => {
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		expect( screen.getByLabelText( /field/i ) ).toHaveValue( 'status' );
		expect( screen.getByLabelText( /operator/i ) ).toHaveValue( 'equals' );
		expect( screen.getByLabelText( /value/i ) ).toHaveValue( 'published' );
	} );

	it( 'typing field fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /field/i ), {
			target: { value: 'category' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			field: 'category',
			operator: 'equals',
			value: 'published',
		} );
	} );

	it( 'changing operator fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /operator/i ), {
			target: { value: 'not_equals' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			field: 'status',
			operator: 'not_equals',
			value: 'published',
		} );
	} );

	it( 'typing value fires onChange with patched rule', () => {
		const onChange = jest.fn();
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ onChange }
				onRemove={ () => {} }
			/>
		);
		fireEvent.change( screen.getByLabelText( /value/i ), {
			target: { value: 'draft' },
		} );
		expect( onChange ).toHaveBeenCalledWith( {
			field: 'status',
			operator: 'equals',
			value: 'draft',
		} );
	} );

	it( 'all 15 operators are selectable', () => {
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		const select = screen.getByLabelText( /operator/i );
		const options = Array.from( select.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toEqual( [
			'equals',
			'not_equals',
			'contains',
			'not_contains',
			'starts_with',
			'ends_with',
			'greater_than',
			'less_than',
			'greater_or_equal',
			'less_or_equal',
			'is_empty',
			'is_not_empty',
			'in_list',
			'not_in_list',
			'regex',
		] );
	} );

	it( 'hides the value input when operator is is_empty', () => {
		render(
			<FilterRuleRow
				value={ { field: 'meta', operator: 'is_empty', value: '' } }
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		expect( screen.queryByLabelText( /value/i ) ).not.toBeInTheDocument();
	} );

	it( 'hides the value input when operator is is_not_empty', () => {
		render(
			<FilterRuleRow
				value={ { field: 'meta', operator: 'is_not_empty', value: '' } }
				onChange={ () => {} }
				onRemove={ () => {} }
			/>
		);
		expect( screen.queryByLabelText( /value/i ) ).not.toBeInTheDocument();
	} );

	it( 'Remove fires onRemove', () => {
		const onRemove = jest.fn();
		render(
			<FilterRuleRow
				value={ baseRule }
				onChange={ () => {} }
				onRemove={ onRemove }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^remove rule$/i } )
		);
		expect( onRemove ).toHaveBeenCalled();
	} );
} );
