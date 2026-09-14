import { fireEvent, render, screen } from '@testing-library/react';
import { DetectSetupButton } from '../create-import/components/DetectSetupButton.jsx';

describe( 'DetectSetupButton', () => {
	it( 'is enabled when AI is configured and the source is ready', () => {
		render(
			<DetectSetupButton
				aiConfigured
				isLoading={ false }
				isReady
				onClick={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: 'Detect setup' } )
		).toBeEnabled();
	} );

	it( 'is disabled with a Settings hint when AI is off', () => {
		render(
			<DetectSetupButton
				aiConfigured={ false }
				isLoading={ false }
				isReady
				onClick={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: 'Detect setup' } )
		).toBeDisabled();
		expect(
			screen.getByText( /Connect a provider under Settings/ )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'link', { name: /Settings/ } )
		).toHaveAttribute(
			'href',
			expect.stringContaining( 'page=flux-importer-settings' )
		);
	} );

	it( 'is disabled with a source hint when the source is not ready', () => {
		render(
			<DetectSetupButton
				aiConfigured
				isLoading={ false }
				isReady={ false }
				onClick={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: 'Detect setup' } )
		).toBeDisabled();
		expect(
			screen.getByText( 'Configure the source first.' )
		).toBeInTheDocument();
		expect(
			screen.queryByText( /Connect a provider/ )
		).not.toBeInTheDocument();
	} );

	it( 'shows only the AI hint when both AI and the source are off', () => {
		render(
			<DetectSetupButton
				aiConfigured={ false }
				isLoading={ false }
				isReady={ false }
				onClick={ jest.fn() }
			/>
		);
		expect(
			screen.getByText( /Connect a provider under Settings/ )
		).toBeInTheDocument();
		expect(
			screen.queryByText( 'Configure the source first.' )
		).not.toBeInTheDocument();
	} );

	it( 'calls onClick when ready', () => {
		const onClick = jest.fn();
		render(
			<DetectSetupButton
				aiConfigured
				isLoading={ false }
				isReady
				onClick={ onClick }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Detect setup' } )
		);
		expect( onClick ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'is busy while loading', () => {
		render(
			<DetectSetupButton
				aiConfigured
				isLoading
				isReady
				onClick={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: /Detecting/ } )
		).toBeDisabled();
	} );
} );
