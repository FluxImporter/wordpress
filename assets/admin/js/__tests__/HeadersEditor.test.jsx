import { render, screen, fireEvent } from '@testing-library/react';
import { HeadersEditor } from '../create-import/components/HeadersEditor.jsx';

describe( 'HeadersEditor', () => {
	it( 'renders existing rows', () => {
		render(
			<HeadersEditor
				value={ [
					{ key: 'Authorization', value: 'Bearer abc' },
					{ key: 'X-Trace', value: '42' },
				] }
				onChange={ () => {} }
			/>
		);
		expect(
			screen.getByDisplayValue( 'Authorization' )
		).toBeInTheDocument();
		expect( screen.getByDisplayValue( 'Bearer abc' ) ).toBeInTheDocument();
		expect( screen.getByDisplayValue( 'X-Trace' ) ).toBeInTheDocument();
		expect( screen.getByDisplayValue( '42' ) ).toBeInTheDocument();
	} );

	it( 'Add header appends a blank row', () => {
		const onChange = jest.fn();
		render(
			<HeadersEditor
				value={ [ { key: 'A', value: '1' } ] }
				onChange={ onChange }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /add header/i } )
		);
		expect( onChange ).toHaveBeenCalledWith( [
			{ key: 'A', value: '1' },
			{ key: '', value: '' },
		] );
	} );

	it( 'editing key fires onChange with updated row', () => {
		const onChange = jest.fn();
		render(
			<HeadersEditor
				value={ [ { key: 'A', value: '1' } ] }
				onChange={ onChange }
			/>
		);
		fireEvent.change( screen.getByDisplayValue( 'A' ), {
			target: { value: 'Authorization' },
		} );
		expect( onChange ).toHaveBeenCalledWith( [
			{ key: 'Authorization', value: '1' },
		] );
	} );

	it( 'editing value fires onChange with updated row', () => {
		const onChange = jest.fn();
		render(
			<HeadersEditor
				value={ [ { key: 'A', value: '1' } ] }
				onChange={ onChange }
			/>
		);
		fireEvent.change( screen.getByDisplayValue( '1' ), {
			target: { value: '2' },
		} );
		expect( onChange ).toHaveBeenCalledWith( [ { key: 'A', value: '2' } ] );
	} );

	it( 'Remove fires onChange dropping the row', () => {
		const onChange = jest.fn();
		render(
			<HeadersEditor
				value={ [
					{ key: 'A', value: '1' },
					{ key: 'B', value: '2' },
				] }
				onChange={ onChange }
			/>
		);
		const removeButtons = screen.getAllByRole( 'button', {
			name: /remove header/i,
		} );
		fireEvent.click( removeButtons[ 0 ] );
		expect( onChange ).toHaveBeenCalledWith( [ { key: 'B', value: '2' } ] );
	} );

	it( 'renders Add header even when value is empty', () => {
		render( <HeadersEditor value={ [] } onChange={ () => {} } /> );
		expect(
			screen.getByRole( 'button', { name: /add header/i } )
		).toBeInTheDocument();
	} );
} );
