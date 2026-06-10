import { render, screen } from '@testing-library/react';
import { RecordPreview } from '../create-import/components/RecordPreview.jsx';

describe( 'RecordPreview', () => {
	it( 'shows the empty hint when no records and no loading / error', () => {
		render(
			<RecordPreview
				records={ [] }
				isLoading={ false }
				error={ null }
				hasRun={ false }
			/>
		);
		expect(
			screen.getByText( /click to fetch a sample/i )
		).toBeInTheDocument();
	} );

	it( 'shows the loading state', () => {
		render(
			<RecordPreview
				records={ [] }
				isLoading={ true }
				error={ null }
				hasRun={ true }
			/>
		);
		expect( screen.getByText( /fetching/i ) ).toBeInTheDocument();
	} );

	it( 'shows the error alert', () => {
		render(
			<RecordPreview
				records={ [] }
				isLoading={ false }
				error={ { message: 'nope' } }
				hasRun={ true }
			/>
		);
		const alert = screen.getByRole( 'alert' );
		expect( alert ).toHaveTextContent( /nope/i );
	} );

	it( 'shows the result count and first record JSON when populated', () => {
		render(
			<RecordPreview
				records={ [
					{ id: 1, title: 'A' },
					{ id: 2, title: 'B' },
				] }
				isLoading={ false }
				error={ null }
				hasRun={ true }
			/>
		);
		expect( screen.getByText( /found 2 records/i ) ).toBeInTheDocument();
		const pre = screen.getByTestId( 'record-preview-json' );
		expect( pre.textContent ).toContain( '"title": "A"' );
	} );

	it( 'shows "Found 0 records" when run returned an empty array', () => {
		render(
			<RecordPreview
				records={ [] }
				isLoading={ false }
				error={ null }
				hasRun={ true }
			/>
		);
		expect( screen.getByText( /found 0 records/i ) ).toBeInTheDocument();
	} );
} );
