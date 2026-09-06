import { render, screen } from '@testing-library/react';
import { PageHeader } from '../create-import/components/PageHeader.jsx';

function renderHeader( overrides = {} ) {
	return render(
		<PageHeader
			name="Products"
			description=""
			status="published"
			isSaving={ false }
			onNameChange={ () => {} }
			onDescriptionChange={ () => {} }
			onSave={ () => {} }
			{ ...overrides }
		/>
	);
}

describe( 'PageHeader', () => {
	it( 'offers "Save as draft" when creating', () => {
		renderHeader( { status: 'draft' } );

		expect(
			screen.getByRole( 'button', { name: 'Save as draft' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Save changes' } )
		).toBeNull();
	} );

	it( 'offers "Save changes" in edit mode', () => {
		renderHeader( { isEditing: true, validationErrors: [] } );

		expect(
			screen.getByRole( 'button', { name: 'Save changes' } )
		).toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Save as draft' } )
		).toBeNull();
	} );

	it( 'lists validation errors returned by the server', () => {
		renderHeader( {
			isEditing: true,
			validationErrors: [
				'unique_field: required',
				'post_type: required',
			],
		} );

		const alert = screen.getByRole( 'alert' );
		expect( alert ).toHaveTextContent( 'unique_field: required' );
		expect( alert ).toHaveTextContent( 'post_type: required' );
	} );

	it( 'renders no alert when there is nothing to fix', () => {
		renderHeader( { isEditing: true, validationErrors: [] } );

		expect( screen.queryByRole( 'alert' ) ).toBeNull();
	} );

	it( 'keeps "Save & run" disabled', () => {
		renderHeader();

		expect(
			screen.getByRole( 'button', { name: 'Save & run' } )
		).toBeDisabled();
	} );

	it( 'disables the save button while a save is in flight', () => {
		renderHeader( { isSaving: true, isEditing: true } );

		expect(
			screen.getByRole( 'button', { name: 'Saving…' } )
		).toBeDisabled();
	} );
} );
