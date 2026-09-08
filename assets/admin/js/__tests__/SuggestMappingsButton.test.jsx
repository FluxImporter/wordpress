import { fireEvent, render, screen } from '@testing-library/react';
import { SuggestMappingsButton } from '../create-import/components/SuggestMappingsButton.jsx';

describe( 'SuggestMappingsButton', () => {
	it( 'is disabled with a hint when AI is off', () => {
		render(
			<SuggestMappingsButton
				aiConfigured={ false }
				isLoading={ false }
				onClick={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: 'Suggest mappings' } )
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

	it( 'calls onClick when configured', () => {
		const onClick = jest.fn();
		render(
			<SuggestMappingsButton
				aiConfigured
				isLoading={ false }
				onClick={ onClick }
			/>
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Suggest mappings' } )
		);
		expect( onClick ).toHaveBeenCalledTimes( 1 );
		expect(
			screen.queryByText( /Connect a provider/ )
		).not.toBeInTheDocument();
	} );

	it( 'is busy while loading', () => {
		render(
			<SuggestMappingsButton
				aiConfigured
				isLoading
				onClick={ jest.fn() }
			/>
		);
		expect(
			screen.getByRole( 'button', { name: /Suggesting/ } )
		).toBeDisabled();
	} );
} );
