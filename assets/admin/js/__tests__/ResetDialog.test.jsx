import { act, fireEvent, render, screen, within } from '@testing-library/react';
import { ResetDialog } from '../settings/components/ResetDialog.jsx';

describe( 'ResetDialog', () => {
	it( 'renders a named dialog with both actions wired', async () => {
		const onConfirm = jest.fn();
		const onCancel = jest.fn();
		await act( async () => {
			render(
				<ResetDialog onConfirm={ onConfirm } onCancel={ onCancel } />
			);
		} );

		const dialog = screen.getByRole( 'dialog', {
			name: 'Reset settings?',
		} );
		fireEvent.click(
			within( dialog ).getByRole( 'button', {
				name: 'Reset to defaults',
			} )
		);
		expect( onConfirm ).toHaveBeenCalledTimes( 1 );

		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: 'Cancel' } )
		);
		expect( onCancel ).toHaveBeenCalledTimes( 1 );
	} );
} );
