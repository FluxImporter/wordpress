import { render, screen, fireEvent } from '@testing-library/react';
import { TitleSourcePicker } from '../create-import/components/TitleSourcePicker.jsx';

describe( 'TitleSourcePicker', () => {
	it( 'renders a labeled source-field select', () => {
		render(
			<TitleSourcePicker
				value="title"
				onChange={ () => {} }
				fields={ [ 'id', 'title' ] }
			/>
		);
		expect( screen.getByLabelText( /title source/i ) ).toHaveValue(
			'title'
		);
	} );

	it( 'fires onChange with the raw string', () => {
		const onChange = jest.fn();
		render(
			<TitleSourcePicker
				value=""
				onChange={ onChange }
				fields={ [ 'id', 'title' ] }
			/>
		);
		fireEvent.change( screen.getByLabelText( /title source/i ), {
			target: { value: 'title' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'title' );
	} );
} );
