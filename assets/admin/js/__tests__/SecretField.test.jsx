import { fireEvent, render, screen } from '@testing-library/react';
import { SecretField } from '../settings/components/SecretField.jsx';

describe( 'SecretField', () => {
	it( 'starts empty and says whether a value is saved', () => {
		const { rerender } = render(
			<SecretField
				label="Redis password"
				value={ undefined }
				isSet={ false }
				onChange={ () => {} }
			/>
		);
		expect( screen.getByLabelText( 'Redis password' ) ).toHaveValue( '' );
		expect( screen.getByText( 'No password saved.' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Clear saved password' } )
		).not.toBeInTheDocument();

		rerender(
			<SecretField
				label="Redis password"
				value={ undefined }
				isSet
				onChange={ () => {} }
			/>
		);
		expect( screen.getByLabelText( 'Redis password' ) ).toHaveValue( '' );
		expect(
			screen.getByText( 'A password is saved.' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Clear saved password' } )
		).toBeInTheDocument();
	} );

	it( 'reports typing and clearing', () => {
		const onChange = jest.fn();
		render(
			<SecretField
				label="Redis password"
				value={ undefined }
				isSet
				onChange={ onChange }
			/>
		);

		fireEvent.change( screen.getByLabelText( 'Redis password' ), {
			target: { value: 'new-pw' },
		} );
		expect( onChange ).toHaveBeenCalledWith( 'new-pw' );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Clear saved password' } )
		);
		expect( onChange ).toHaveBeenLastCalledWith( '' );
	} );

	it( 'explains a pending clear', () => {
		render(
			<SecretField
				label="Redis password"
				value=""
				isSet
				onChange={ () => {} }
			/>
		);
		expect(
			screen.getByText(
				'The saved password will be removed when you save.'
			)
		).toBeInTheDocument();
	} );

	it( 'is disabled with the locked help when locked', () => {
		render(
			<SecretField
				label="Redis password"
				value={ undefined }
				isSet
				disabled
				lockedHelp="Defined in wp-config.php."
				onChange={ () => {} }
			/>
		);
		expect( screen.getByLabelText( 'Redis password' ) ).toBeDisabled();
		expect(
			screen.getByText( 'Defined in wp-config.php.' )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Clear saved password' } )
		).not.toBeInTheDocument();
	} );
} );
