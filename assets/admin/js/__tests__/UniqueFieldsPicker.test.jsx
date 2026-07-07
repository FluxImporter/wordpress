import { render, screen, fireEvent } from '@testing-library/react';
import { UniqueFieldsPicker } from '../create-import/components/UniqueFieldsPicker.jsx';

describe( 'UniqueFieldsPicker', () => {
	it( 'renders one checkbox per field', () => {
		render(
			<UniqueFieldsPicker
				value={ [] }
				onChange={ () => {} }
				fields={ [ 'id', 'sku' ] }
			/>
		);
		expect( screen.getByLabelText( 'id' ) ).toBeInTheDocument();
		expect( screen.getByLabelText( 'sku' ) ).toBeInTheDocument();
	} );

	it( 'reflects the current value with checked state', () => {
		render(
			<UniqueFieldsPicker
				value={ [ 'sku' ] }
				onChange={ () => {} }
				fields={ [ 'id', 'sku' ] }
			/>
		);
		expect( screen.getByLabelText( 'id' ) ).not.toBeChecked();
		expect( screen.getByLabelText( 'sku' ) ).toBeChecked();
	} );

	it( 'checking a box adds the field to value', () => {
		const onChange = jest.fn();
		render(
			<UniqueFieldsPicker
				value={ [] }
				onChange={ onChange }
				fields={ [ 'id', 'sku' ] }
			/>
		);
		fireEvent.click( screen.getByLabelText( 'sku' ) );
		expect( onChange ).toHaveBeenCalledWith( [ 'sku' ] );
	} );

	it( 'unchecking a box removes the field from value', () => {
		const onChange = jest.fn();
		render(
			<UniqueFieldsPicker
				value={ [ 'id', 'sku' ] }
				onChange={ onChange }
				fields={ [ 'id', 'sku' ] }
			/>
		);
		fireEvent.click( screen.getByLabelText( 'id' ) );
		expect( onChange ).toHaveBeenCalledWith( [ 'sku' ] );
	} );

	it( 'shows helper text when no fields discovered', () => {
		render(
			<UniqueFieldsPicker
				value={ [] }
				onChange={ () => {} }
				fields={ [] }
			/>
		);
		expect(
			screen.getByText( /no source fields discovered/i )
		).toBeInTheDocument();
	} );
} );
