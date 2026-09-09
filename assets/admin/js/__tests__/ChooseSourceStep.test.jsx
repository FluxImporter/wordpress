import { render, screen, fireEvent } from '@testing-library/react';
import { ChooseSourceStep } from '../create-import/steps/ChooseSourceStep.jsx';

describe( 'ChooseSourceStep', () => {
	it( 'renders the two source-type cards', () => {
		render(
			<ChooseSourceStep
				sourceConfig={ { type: '' } }
				onSelect={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'API' ) ).toBeInTheDocument();
		expect( screen.getByText( 'File' ) ).toBeInTheDocument();
	} );

	it( 'offers no XML or CSV card — they are file formats, not source types', () => {
		render(
			<ChooseSourceStep
				sourceConfig={ { type: '' } }
				onSelect={ jest.fn() }
			/>
		);
		expect( screen.queryByText( 'XML' ) ).not.toBeInTheDocument();
		expect( screen.queryByText( 'CSV' ) ).not.toBeInTheDocument();
		expect(
			screen.getAllByRole( 'button', { name: /API|File/ } )
		).toHaveLength( 2 );
	} );

	it( 'says the File card takes all three formats', () => {
		render(
			<ChooseSourceStep
				sourceConfig={ { type: '' } }
				onSelect={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( /JSON, CSV, or XML file/i )
		).toBeInTheDocument();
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

		fireEvent.click( screen.getByText( 'API' ).closest( 'button' ) );
		expect( onSelect ).toHaveBeenCalledWith( 'api' );
	} );
} );
