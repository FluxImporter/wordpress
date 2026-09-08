import { render, screen } from '@testing-library/react';
import { SuggestionSummary } from '../create-import/components/SuggestionSummary.jsx';

describe( 'SuggestionSummary', () => {
	it( 'renders nothing without a result', () => {
		const { container } = render( <SuggestionSummary result={ null } /> );
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'shows the chip, the reasoning and the dropped count', () => {
		render(
			<SuggestionSummary
				result={ {
					confidence: 0.82,
					reasoning: 'SKU identifies products.',
					dropped: [ {}, {} ],
					mappings: [],
				} }
			/>
		);
		expect(
			screen.getByText( 'High confidence (82%)' )
		).toBeInTheDocument();
		expect(
			screen.getByText( 'SKU identifies products.' )
		).toBeInTheDocument();
		expect(
			screen.getByText( '2 suggestions were not applied.' )
		).toBeInTheDocument();
	} );

	it( 'uses the singular form for one dropped suggestion', () => {
		render(
			<SuggestionSummary
				result={ {
					confidence: 0.82,
					reasoning: '',
					dropped: [ {} ],
					mappings: [],
				} }
			/>
		);
		expect(
			screen.getByText( '1 suggestion was not applied.' )
		).toBeInTheDocument();
	} );

	it( 'thresholds', () => {
		const { rerender } = render(
			<SuggestionSummary
				result={ { confidence: 0.5, reasoning: '', dropped: [] } }
			/>
		);
		expect(
			screen.getByText( 'Medium confidence (50%)' )
		).toBeInTheDocument();
		rerender(
			<SuggestionSummary
				result={ { confidence: 0.1, reasoning: '', dropped: [] } }
			/>
		);
		expect(
			screen.getByText( 'Low confidence (10%)' )
		).toBeInTheDocument();
		expect( screen.queryByText( /dropped/ ) ).not.toBeInTheDocument();
	} );
} );
