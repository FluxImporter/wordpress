import { fireEvent, render, screen } from '@testing-library/react';
import { ConfirmDialog } from '../shared/ConfirmDialog.jsx';

describe( 'ConfirmDialog', () => {
	it( 'renders as a modal dialog with its copy', () => {
		render(
			<ConfirmDialog
				title="Cancel this run?"
				body="Progress so far is kept."
				confirmLabel="Cancel run"
				onConfirm={ jest.fn() }
				onCancel={ jest.fn() }
			/>
		);
		const dialog = screen.getByRole( 'dialog' );
		expect( dialog ).toHaveAttribute( 'aria-modal', 'true' );
		expect( dialog ).toHaveTextContent( /progress so far is kept/i );
	} );

	it( 'calls onConfirm for the confirm action', () => {
		const onConfirm = jest.fn();
		render(
			<ConfirmDialog
				title="Cancel this run?"
				body="Progress so far is kept."
				confirmLabel="Cancel run"
				onConfirm={ onConfirm }
				onCancel={ jest.fn() }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^cancel run$/i } )
		);
		expect( onConfirm ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'calls onCancel for the dismiss action', () => {
		const onCancel = jest.fn();
		render(
			<ConfirmDialog
				title="Cancel this run?"
				body="Progress so far is kept."
				confirmLabel="Cancel run"
				cancelLabel="Keep running"
				onConfirm={ jest.fn() }
				onCancel={ onCancel }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: /^keep running$/i } )
		);
		expect( onCancel ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'defaults the dismiss label to Cancel', () => {
		render(
			<ConfirmDialog
				title="Cancel this run?"
				body="Progress so far is kept."
				confirmLabel="Cancel run"
				onConfirm={ jest.fn() }
				onCancel={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: /^cancel$/i } )
		).toBeInTheDocument();
	} );
} );
