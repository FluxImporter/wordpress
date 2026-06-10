import { render, screen, fireEvent } from '@testing-library/react';
import { StepIndicator } from '../create-import/components/StepIndicator.jsx';

const STEPS = [
	{ id: 'source', label: 'Choose data source' },
	{ id: 'configure', label: 'Configure source' },
	{ id: 'filters', label: 'Filters' },
	{ id: 'destination', label: 'Set destination' },
	{ id: 'mapping', label: 'Map fields' },
];

describe( 'StepIndicator', () => {
	it( 'renders all five step labels', () => {
		render(
			<StepIndicator
				steps={ STEPS }
				currentStep={ 0 }
				onGoToStep={ jest.fn() }
			/>
		);
		for ( const step of STEPS ) {
			expect( screen.getByText( step.label ) ).toBeInTheDocument();
		}
	} );

	it( 'marks the current step with aria-current="step"', () => {
		render(
			<StepIndicator
				steps={ STEPS }
				currentStep={ 2 }
				onGoToStep={ jest.fn() }
			/>
		);
		const current = screen.getByText( 'Filters' ).closest( 'button' );
		expect( current ).toHaveAttribute( 'aria-current', 'step' );
	} );

	it( 'click calls onGoToStep with the target index', () => {
		const onGoToStep = jest.fn();
		render(
			<StepIndicator
				steps={ STEPS }
				currentStep={ 0 }
				onGoToStep={ onGoToStep }
			/>
		);
		fireEvent.click( screen.getByText( 'Map fields' ) );
		expect( onGoToStep ).toHaveBeenCalledWith( 4 );
	} );

	it( 'steps before currentStep render with the completed state', () => {
		render(
			<StepIndicator
				steps={ STEPS }
				currentStep={ 3 }
				onGoToStep={ jest.fn() }
			/>
		);
		const completed = screen.getByText( 'Filters' ).closest( 'button' );
		expect( completed ).toHaveAttribute( 'data-state', 'completed' );
	} );
} );
