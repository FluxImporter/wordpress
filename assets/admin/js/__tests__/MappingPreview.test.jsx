import { render, screen } from '@testing-library/react';
import { MappingPreview } from '../create-import/components/MappingPreview.jsx';

describe( 'MappingPreview', () => {
	it( 'shows the hint when preview is empty and not loading', () => {
		render(
			<MappingPreview preview={ [] } isLoading={ false } error={ null } />
		);
		expect(
			screen.getByText( /add a mapping to see/i )
		).toBeInTheDocument();
	} );

	it( 'shows the loading state', () => {
		render(
			<MappingPreview preview={ [] } isLoading={ true } error={ null } />
		);
		expect( screen.getByText( /rendering preview/i ) ).toBeInTheDocument();
	} );

	it( 'shows the error alert', () => {
		render(
			<MappingPreview
				preview={ [] }
				isLoading={ false }
				error={ { message: 'boom' } }
			/>
		);
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /boom/i );
	} );

	it( 'renders one source + mapped pair per item', () => {
		render(
			<MappingPreview
				preview={ [
					{
						record: { title: 'A' },
						mapped: {
							core: { post_title: 'A' },
							meta: {},
							tax: {},
							title: 'A',
							content: '',
							warnings: [],
						},
					},
					{
						record: { title: 'B' },
						mapped: {
							core: { post_title: 'B' },
							meta: {},
							tax: {},
							title: 'B',
							content: '',
							warnings: [],
						},
					},
				] }
				isLoading={ false }
				error={ null }
			/>
		);
		expect(
			screen.getByTestId( 'mapping-preview-record-0' )
		).toBeInTheDocument();
		expect(
			screen.getByTestId( 'mapping-preview-record-1' )
		).toBeInTheDocument();
		expect(
			screen.getByTestId( 'mapping-preview-mapped-0' ).textContent
		).toContain( '"post_title": "A"' );
	} );

	it( 'renders warnings when the mapped item has them', () => {
		render(
			<MappingPreview
				preview={ [
					{
						record: { title: 'A' },
						mapped: {
							core: {},
							meta: {},
							tax: {},
							title: 'A',
							content: '',
							warnings: [ 'unknown_destination:wat' ],
						},
					},
				] }
				isLoading={ false }
				error={ null }
			/>
		);
		expect(
			screen.getByText( /unknown_destination:wat/i )
		).toBeInTheDocument();
	} );
} );
