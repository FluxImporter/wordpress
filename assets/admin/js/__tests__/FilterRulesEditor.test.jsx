import { render, screen, fireEvent } from '@testing-library/react';
import { FilterRulesEditor } from '../create-import/components/FilterRulesEditor.jsx';

describe( 'FilterRulesEditor', () => {
	it( 'renders one row per rule', () => {
		render(
			<FilterRulesEditor
				value={ [
					{ field: 'status', operator: 'equals', value: 'published' },
					{ field: 'type', operator: 'not_equals', value: 'draft' },
				] }
				onChange={ () => {} }
				logic="AND"
				onLogicChange={ () => {} }
			/>
		);
		expect( screen.getByDisplayValue( 'status' ) ).toBeInTheDocument();
		expect( screen.getByDisplayValue( 'type' ) ).toBeInTheDocument();
	} );

	it( 'Add rule appends a default rule', () => {
		const onChange = jest.fn();
		render(
			<FilterRulesEditor
				value={ [
					{ field: 'status', operator: 'equals', value: 'a' },
				] }
				onChange={ onChange }
				logic="AND"
				onLogicChange={ () => {} }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^add rule$/i } )
		);
		expect( onChange ).toHaveBeenCalledWith( [
			{ field: 'status', operator: 'equals', value: 'a' },
			{ field: '', operator: 'equals', value: '' },
		] );
	} );

	it( 'editing a row fires onChange with the patched array', () => {
		const onChange = jest.fn();
		render(
			<FilterRulesEditor
				value={ [
					{ field: 'status', operator: 'equals', value: 'a' },
					{ field: 'type', operator: 'equals', value: 'b' },
				] }
				onChange={ onChange }
				logic="AND"
				onLogicChange={ () => {} }
			/>
		);
		const fields = screen.getAllByLabelText( /field/i );
		fireEvent.change( fields[ 0 ], { target: { value: 'category' } } );
		expect( onChange ).toHaveBeenCalledWith( [
			{ field: 'category', operator: 'equals', value: 'a' },
			{ field: 'type', operator: 'equals', value: 'b' },
		] );
	} );

	it( 'Remove rule drops the row at that index', () => {
		const onChange = jest.fn();
		render(
			<FilterRulesEditor
				value={ [
					{ field: 'status', operator: 'equals', value: 'a' },
					{ field: 'type', operator: 'equals', value: 'b' },
				] }
				onChange={ onChange }
				logic="AND"
				onLogicChange={ () => {} }
			/>
		);
		const removeButtons = screen.getAllByRole( 'button', {
			name: /^remove rule$/i,
		} );
		fireEvent.click( removeButtons[ 0 ] );
		expect( onChange ).toHaveBeenCalledWith( [
			{ field: 'type', operator: 'equals', value: 'b' },
		] );
	} );

	it( 'AND/OR <select> renders the current logic and fires onLogicChange', () => {
		const onLogicChange = jest.fn();
		render(
			<FilterRulesEditor
				value={ [] }
				onChange={ () => {} }
				logic="OR"
				onLogicChange={ onLogicChange }
			/>
		);
		const select = screen.getByLabelText( /match logic/i );
		expect( select ).toHaveValue( 'OR' );
		fireEvent.change( select, { target: { value: 'AND' } } );
		expect( onLogicChange ).toHaveBeenCalledWith( 'AND' );
	} );

	it( 'renders Add rule even when value is empty', () => {
		render(
			<FilterRulesEditor
				value={ [] }
				onChange={ () => {} }
				logic="AND"
				onLogicChange={ () => {} }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: /^add rule$/i } )
		).toBeInTheDocument();
	} );
} );
