import { render, screen, fireEvent } from '@testing-library/react';
import { ChooseSourceStep } from '../create-import/steps/ChooseSourceStep.jsx';

describe( 'ChooseSourceStep', () => {
	it( 'renders four source-type cards', () => {
		render(
			<ChooseSourceStep
				sourceConfig={ { type: '' } }
				onSelect={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'API' ) ).toBeInTheDocument();
		expect( screen.getByText( 'File' ) ).toBeInTheDocument();
		expect( screen.getByText( 'XML' ) ).toBeInTheDocument();
		expect( screen.getByText( 'CSV' ) ).toBeInTheDocument();
	} );

	it( 'marks the selected card with data-selected="true"', () => {
		render(
			<ChooseSourceStep
				sourceConfig={ { type: 'api' } }
				onSelect={ jest.fn() }
			/>
		);
		const apiCard = screen.getByText( 'API' ).closest( 'button' );
		expect( apiCard ).toHaveAttribute( 'data-selected', 'true' );

		const fileCard = screen.getByText( 'File' ).closest( 'button' );
		expect( fileCard ).toHaveAttribute( 'data-selected', 'false' );
	} );

	it( 'fires onSelect with the source-type id when a card is clicked', () => {
		const onSelect = jest.fn();
		render(
			<ChooseSourceStep
				sourceConfig={ { type: '' } }
				onSelect={ onSelect }
			/>
		);

		fireEvent.click( screen.getByText( 'File' ).closest( 'button' ) );
		expect( onSelect ).toHaveBeenCalledWith( 'file' );

		fireEvent.click( screen.getByText( 'XML' ).closest( 'button' ) );
		expect( onSelect ).toHaveBeenCalledWith( 'xml' );
	} );
} );
