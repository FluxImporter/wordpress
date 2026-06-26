import { render, screen } from '@testing-library/react';
import { FilterPreview } from '../create-import/components/FilterPreview.jsx';

describe( 'FilterPreview', () => {
	it( 'shows the hint when no rules have run yet', () => {
		render(
			<FilterPreview
				total={ 10 }
				filtered={ [] }
				isLoading={ false }
				error={ null }
				hasRun={ false }
			/>
		);
		expect( screen.getByText( /add a rule to see/i ) ).toBeInTheDocument();
	} );

	it( 'shows the loading state', () => {
		render(
			<FilterPreview
				total={ 10 }
				filtered={ [] }
				isLoading={ true }
				error={ null }
				hasRun={ true }
			/>
		);
		expect( screen.getByText( /filtering sample/i ) ).toBeInTheDocument();
	} );

	it( 'shows the error alert', () => {
		render(
			<FilterPreview
				total={ 10 }
				filtered={ [] }
				isLoading={ false }
				error={ { message: 'bad regex' } }
				hasRun={ true }
			/>
		);
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /bad regex/i );
	} );

	it( 'shows "N of M records pass" + first record JSON when populated', () => {
		render(
			<FilterPreview
				total={ 5 }
				filtered={ [
					{ id: 1, title: 'A' },
					{ id: 2, title: 'B' },
				] }
				isLoading={ false }
				error={ null }
				hasRun={ true }
			/>
		);
		expect(
			screen.getByText( /2 of 5 records pass/i )
		).toBeInTheDocument();
		const pre = screen.getByTestId( 'filter-preview-json' );
		expect( pre.textContent ).toContain( '"title": "A"' );
	} );

	it( 'shows "0 of M records pass" when filtered is empty', () => {
		render(
			<FilterPreview
				total={ 5 }
				filtered={ [] }
				isLoading={ false }
				error={ null }
				hasRun={ true }
			/>
		);
		expect(
			screen.getByText( /0 of 5 records pass/i )
		).toBeInTheDocument();
	} );
} );
