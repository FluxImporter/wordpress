import { render, screen, fireEvent } from '@testing-library/react';
import { SelectableCard } from '../create-import/components/SelectableCard.jsx';

describe( 'SelectableCard', () => {
	it( 'renders title and description', () => {
		render(
			<SelectableCard
				title="API"
				description="Pull records from an HTTP endpoint"
				isSelected={ false }
				onClick={ jest.fn() }
			/>
		);
		expect( screen.getByText( 'API' ) ).toBeInTheDocument();
		expect(
			screen.getByText( /pull records from an http endpoint/i )
		).toBeInTheDocument();
	} );

	it( 'reflects selected state via data-selected attribute', () => {
		const { rerender } = render(
			<SelectableCard
				title="API"
				description="x"
				isSelected={ false }
				onClick={ jest.fn() }
			/>
		);
		expect( screen.getByRole( 'button' ) ).toHaveAttribute(
			'data-selected',
			'false'
		);

		rerender(
			<SelectableCard
				title="API"
				description="x"
				isSelected={ true }
				onClick={ jest.fn() }
			/>
		);
		expect( screen.getByRole( 'button' ) ).toHaveAttribute(
			'data-selected',
			'true'
		);
	} );

	it( 'fires onClick when clicked', () => {
		const onClick = jest.fn();
		render(
			<SelectableCard
				title="API"
				description="x"
				isSelected={ false }
				onClick={ onClick }
			/>
		);
		fireEvent.click( screen.getByRole( 'button' ) );
		expect( onClick ).toHaveBeenCalledTimes( 1 );
	} );
} );
