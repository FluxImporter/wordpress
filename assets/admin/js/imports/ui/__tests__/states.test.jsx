import { fireEvent, render, screen } from '@testing-library/react';
import {
	EmptyState,
	Forbidden,
	LoadFailed,
	LoadingRows,
	SiteLocked,
} from '../states.jsx';

describe( 'states', () => {
	it( 'loading keeps the table shape and says what loads', () => {
		render(
			<LoadingRows label="Loading templates" rows={ 3 } columns={ 4 } />
		);

		const status = screen.getByRole( 'status', {
			name: 'Loading templates',
		} );
		expect( status ).toHaveAttribute( 'aria-busy', 'true' );
		expect( status.querySelectorAll( 'tbody tr' ) ).toHaveLength( 3 );
		expect(
			status.querySelectorAll( 'tbody tr:first-child td' )
		).toHaveLength( 4 );
	} );

	it( 'empty shows its title, line and extra content', () => {
		render(
			<EmptyState
				title="No templates yet"
				text="Save one from the wizard."
			>
				<a href="#wizard">Open the wizard</a>
			</EmptyState>
		);

		expect(
			screen.getByRole( 'heading', { name: 'No templates yet' } )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Save one from the wizard.' )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: 'Open the wizard' } )
		).toBeInTheDocument();
	} );

	it( 'failed says it is safe and retries', () => {
		const onRetry = jest.fn();
		render(
			<LoadFailed
				title="Templates could not be loaded."
				error={ { code: 'fetch_error' } }
				onRetry={ onRetry }
			/>
		);

		expect( screen.getByRole( 'alert' ) ).toHaveTextContent(
			'Templates could not be loaded. The server did not answer. Your imports are not affected.'
		);
		fireEvent.click( screen.getByRole( 'button', { name: 'Try again' } ) );
		expect( onRetry ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'forbidden says who can import', () => {
		render( <Forbidden /> );

		expect(
			screen.getByRole( 'heading', {
				name: 'Only administrators can import.',
			} )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'Ask an administrator of this site for access.' )
		).toBeInTheDocument();
	} );

	it( 'site locked for an import says the page waits and updates by itself', () => {
		render( <SiteLocked kind="import" /> );

		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'A site import is running. Imports, schedules and the wizard wait until it ends. This page updates by itself.'
		);
	} );

	it( 'site locked for an export says scheduled runs wait', () => {
		render( <SiteLocked kind="export" /> );

		expect( screen.getByRole( 'status' ) ).toHaveTextContent(
			'The site is locked for an export. Scheduled runs wait until it ends.'
		);
	} );
} );
