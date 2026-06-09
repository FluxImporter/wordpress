import { render, screen, fireEvent } from '@testing-library/react';
import { StepNavigation } from '../create-import/components/StepNavigation.jsx';

describe( 'StepNavigation', () => {
	it( 'disables Previous on the first step', () => {
		render(
			<StepNavigation
				currentStep={ 0 }
				lastStep={ 4 }
				onPrev={ jest.fn() }
				onNext={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: /previous/i } )
		).toBeDisabled();
		expect( screen.getByRole( 'button', { name: /next/i } ) ).toBeEnabled();
	} );

	it( 'disables Next on the last step', () => {
		render(
			<StepNavigation
				currentStep={ 4 }
				lastStep={ 4 }
				onPrev={ jest.fn() }
				onNext={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: /next/i } )
		).toBeDisabled();
		expect(
			screen.getByRole( 'button', { name: /previous/i } )
		).toBeEnabled();
	} );

	it( 'click handlers fire on intermediate steps', () => {
		const onPrev = jest.fn();
		const onNext = jest.fn();
		render(
			<StepNavigation
				currentStep={ 2 }
				lastStep={ 4 }
				onPrev={ onPrev }
				onNext={ onNext }
			/>
		);
		fireEvent.click( screen.getByRole( 'button', { name: /previous/i } ) );
		fireEvent.click( screen.getByRole( 'button', { name: /next/i } ) );
		expect( onPrev ).toHaveBeenCalledTimes( 1 );
		expect( onNext ).toHaveBeenCalledTimes( 1 );
	} );
} );
