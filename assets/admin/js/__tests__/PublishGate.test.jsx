import { fireEvent, render, screen } from '@testing-library/react';
import { PublishGate } from '../run-import/components/PublishGate.jsx';

describe( 'PublishGate', () => {
	it( 'explains that the importer must be published', () => {
		render(
			<PublishGate
				onPublish={ jest.fn() }
				isPublishing={ false }
				validationErrors={ [] }
				error={ null }
			/>
		);
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /draft/i );
	} );

	it( 'calls onPublish when the button is clicked', () => {
		const onPublish = jest.fn();
		render(
			<PublishGate
				onPublish={ onPublish }
				isPublishing={ false }
				validationErrors={ [] }
				error={ null }
			/>
		);
		fireEvent.click( screen.getByRole( 'button', { name: /^publish$/i } ) );
		expect( onPublish ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'disables the button and shows progress while publishing', () => {
		render(
			<PublishGate
				onPublish={ jest.fn() }
				isPublishing={ true }
				validationErrors={ [] }
				error={ null }
			/>
		);
		const button = screen.getByRole( 'button', { name: /publishing/i } );
		expect( button ).toBeDisabled();
	} );

	it( 'lists every validation reason from the server', () => {
		render(
			<PublishGate
				onPublish={ jest.fn() }
				isPublishing={ false }
				validationErrors={ [
					'mapping_required',
					'unique_field_required',
				] }
				error={ {
					code: 'validation_failed',
					message: 'Importer is not valid',
					status: 422,
					data: null,
				} }
			/>
		);
		expect( screen.getByText( 'mapping_required' ) ).toBeInTheDocument();
		expect(
			screen.getByText( 'unique_field_required' )
		).toBeInTheDocument();
	} );

	it( 'shows a bare error message when there are no itemized reasons', () => {
		render(
			<PublishGate
				onPublish={ jest.fn() }
				isPublishing={ false }
				validationErrors={ [] }
				error={ {
					code: 'network_error',
					message: 'offline',
					status: 0,
					data: null,
				} }
			/>
		);
		expect( screen.getByText( /offline/i ) ).toBeInTheDocument();
	} );
} );
