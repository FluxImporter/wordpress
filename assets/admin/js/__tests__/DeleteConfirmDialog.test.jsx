import { render, screen, fireEvent } from '@testing-library/react';
import { DeleteConfirmDialog } from '../main/components/DeleteConfirmDialog.jsx';

const TARGET = { id: 'imp-1', name: 'Products' };

describe( 'DeleteConfirmDialog', () => {
	it( 'renders nothing when target is null', () => {
		const { container } = render(
			<DeleteConfirmDialog
				target={ null }
				onConfirm={ jest.fn() }
				onCancel={ jest.fn() }
			/>
		);
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'disables Confirm until the name matches', () => {
		render(
			<DeleteConfirmDialog
				target={ TARGET }
				onConfirm={ jest.fn() }
				onCancel={ jest.fn() }
			/>
		);
		const confirm = screen.getByRole( 'button', { name: /^delete$/i } );
		expect( confirm ).toBeDisabled();

		fireEvent.change( screen.getByRole( 'textbox' ), {
			target: { value: 'Products' },
		} );
		expect( confirm ).toBeEnabled();
	} );

	it( 'calls onConfirm when the name matches and Confirm is clicked', () => {
		const onConfirm = jest.fn();
		render(
			<DeleteConfirmDialog
				target={ TARGET }
				onConfirm={ onConfirm }
				onCancel={ jest.fn() }
			/>
		);
		fireEvent.change( screen.getByRole( 'textbox' ), {
			target: { value: 'Products' },
		} );
		fireEvent.click( screen.getByRole( 'button', { name: /^delete$/i } ) );
		expect( onConfirm ).toHaveBeenCalledWith( TARGET );
	} );

	it( 'calls onCancel when Cancel is clicked', () => {
		const onCancel = jest.fn();
		render(
			<DeleteConfirmDialog
				target={ TARGET }
				onConfirm={ jest.fn() }
				onCancel={ onCancel }
			/>
		);
		fireEvent.click( screen.getByRole( 'button', { name: /cancel/i } ) );
		expect( onCancel ).toHaveBeenCalled();
	} );
} );
