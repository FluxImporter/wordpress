import { render, screen, fireEvent } from '@testing-library/react';
import { SourceFieldPicker } from '../create-import/components/SourceFieldPicker.jsx';

describe( 'SourceFieldPicker', () => {
	it( 'renders one <option> per field plus a placeholder option', () => {
		render(
			<SourceFieldPicker
				value=""
				onChange={ () => {} }
				fields={ [ 'id', 'title', 'author.name' ] }
			/>
		);
		const select = screen.getByRole( 'combobox' );
		const options = Array.from( select.querySelectorAll( 'option' ) ).map(
			( o ) => o.value
		);
		expect( options ).toEqual( [ '', 'id', 'title', 'author.name' ] );
	} );

	it( 'reflects the current value', () => {
		render(
			<SourceFieldPicker
				value="title"
				onChange={ () => {} }
				fields={ [ 'id', 'title' ] }
			/>
		);
		expect( screen.getByRole( 'combobox' ) ).toHaveValue( 'title' );
	} );

	it( 'fires onChange with the raw string', () => {
		const onChange = jest.fn();
		render(
			<SourceFieldPicker
				value=""
				onChange={ onChange }
				fields={ [ 'id', 'title' ] }
			/>
		);
		fireEvent.change( screen.getByRole( 'combobox' ), {
			target: { value: 'title' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'title' );
	} );

	it( 'disables the select when fields is empty', () => {
		render(
			<SourceFieldPicker value="" onChange={ () => {} } fields={ [] } />
		);
		expect( screen.getByRole( 'combobox' ) ).toBeDisabled();
	} );

	it( 'disables when disabled prop is true', () => {
		render(
			<SourceFieldPicker
				value=""
				onChange={ () => {} }
				fields={ [ 'id' ] }
				disabled
			/>
		);
		expect( screen.getByRole( 'combobox' ) ).toBeDisabled();
	} );
} );
