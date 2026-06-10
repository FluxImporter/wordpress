import { render, screen } from '@testing-library/react';
import { EmptyState } from '../main/components/EmptyState.jsx';

describe( 'EmptyState', () => {
	it( 'renders a headline and a create CTA pointing at the wizard slug', () => {
		render( <EmptyState /> );
		expect(
			screen.getByRole( 'heading', { name: /no importers yet/i } )
		).toBeInTheDocument();
		const cta = screen.getByRole( 'link', {
			name: /create your first importer/i,
		} );
		expect( cta ).toHaveAttribute(
			'href',
			'admin.php?page=flux-importer-create'
		);
	} );
} );
