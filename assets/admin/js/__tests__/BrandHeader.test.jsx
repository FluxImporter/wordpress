import { render, screen } from '@testing-library/react';
import { BrandHeader } from '../shared/BrandHeader.jsx';

describe( 'BrandHeader', () => {
	it( 'names the page in its h1 and hides the decorative brand from screen readers', () => {
		const { container } = render( <BrandHeader title="Imports" /> );

		expect(
			screen.getByRole( 'heading', { level: 1, name: 'Imports' } )
		).toBeInTheDocument();
		expect(
			container.querySelector( '.flux-admin__brand' )
		).toHaveAttribute( 'aria-hidden', 'true' );
		expect(
			container.querySelector( '.flux-admin__actions' )
		).not.toBeInTheDocument();
		// Core moves the admin notices under it.
		expect(
			container.querySelector( '.flux-admin__header + hr.wp-header-end' )
		).toBeInTheDocument();
	} );

	it( 'puts its actions after the title', () => {
		render(
			<BrandHeader title="Imports">
				<a href="#new">New import</a>
			</BrandHeader>
		);

		const link = screen.getByRole( 'link', { name: 'New import' } );
		expect( link.closest( '.flux-admin__actions' ) ).not.toBeNull();
	} );
} );
