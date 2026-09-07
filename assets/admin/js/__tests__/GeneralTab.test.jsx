import { fireEvent, render, screen } from '@testing-library/react';
import { GeneralTab } from '../settings/components/GeneralTab.jsx';

const DRAFT = {
	general: { chunk_size: 50 },
	reconciliation: { enabled: true },
};

describe( 'GeneralTab', () => {
	it( 'renders both controls from the draft', () => {
		render(
			<GeneralTab
				draft={ DRAFT }
				fieldErrors={ {} }
				onChange={ () => {} }
			/>
		);
		expect( screen.getByLabelText( 'Chunk size' ) ).toHaveValue( 50 );
		expect(
			screen.getByRole( 'checkbox', {
				name: 'Reconcile removed records',
			} )
		).toBeChecked();
	} );

	it( 'reports changes with section and name', () => {
		const onChange = jest.fn();
		render(
			<GeneralTab
				draft={ DRAFT }
				fieldErrors={ {} }
				onChange={ onChange }
			/>
		);

		fireEvent.change( screen.getByLabelText( 'Chunk size' ), {
			target: { value: '2' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'general', 'chunk_size', '2' );

		fireEvent.click(
			screen.getByRole( 'checkbox', {
				name: 'Reconcile removed records',
			} )
		);
		expect( onChange ).toHaveBeenCalledWith(
			'reconciliation',
			'enabled',
			false
		);
	} );

	it( 'shows an inline error under the field it names', () => {
		render(
			<GeneralTab
				draft={ DRAFT }
				fieldErrors={ { 'general.chunk_size': 'range' } }
				onChange={ () => {} }
			/>
		);
		expect(
			screen.getAllByText( 'This value is out of range.' ).length
		).toBeGreaterThan( 0 );
	} );

	it( 'renders an empty draft without crashing', () => {
		render(
			<GeneralTab draft={ {} } fieldErrors={ {} } onChange={ () => {} } />
		);
		expect( screen.getByLabelText( 'Chunk size' ) ).toHaveValue( null );
	} );
} );
