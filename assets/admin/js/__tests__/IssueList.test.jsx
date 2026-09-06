import { render, screen } from '@testing-library/react';
import { IssueList } from '../run-import/components/IssueList.jsx';

describe( 'IssueList', () => {
	it( 'renders nothing for an empty list', () => {
		const { container } = render(
			<IssueList title="Errors" items={ [] } tone="error" />
		);
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'renders nothing when items is absent', () => {
		const { container } = render(
			<IssueList title="Errors" items={ undefined } tone="error" />
		);
		expect( container ).toBeEmptyDOMElement();
	} );

	it( 'lists every item with a count in the heading', () => {
		render(
			<IssueList
				title="Errors"
				items={ [ 'title_required', 'identity_unresolved' ] }
				tone="error"
			/>
		);
		expect( screen.getByText( 'title_required' ) ).toBeInTheDocument();
		expect( screen.getByText( 'identity_unresolved' ) ).toBeInTheDocument();
		expect( screen.getByRole( 'heading' ) ).toHaveTextContent( '2' );
	} );

	it( 'keeps duplicate reasons distinct', () => {
		render(
			<IssueList
				title="Errors"
				items={ [ 'title_required', 'title_required' ] }
				tone="error"
			/>
		);
		expect( screen.getAllByText( 'title_required' ) ).toHaveLength( 2 );
	} );
} );
