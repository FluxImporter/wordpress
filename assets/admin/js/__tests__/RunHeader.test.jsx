import { render, screen } from '@testing-library/react';
import { RunHeader } from '../run-import/components/RunHeader.jsx';

const importer = {
	id: 'imp-1',
	name: 'Products from API',
	source_type: 'api',
	entity_type: 'post',
	status: 'published',
};

describe( 'RunHeader', () => {
	it( 'renders the importer name as a level-2 heading', () => {
		render( <RunHeader importer={ importer } /> );
		expect(
			screen.getByRole( 'heading', {
				level: 2,
				name: /products from api/i,
			} )
		).toBeInTheDocument();
	} );

	it( 'renders source, entity and status chips', () => {
		render( <RunHeader importer={ importer } /> );
		expect( screen.getByText( /^API$/i ) ).toBeInTheDocument();
		expect( screen.getByText( /^Post$/i ) ).toBeInTheDocument();
		expect( screen.getByText( /^published$/i ) ).toBeInTheDocument();
	} );

	it( 'falls back to a placeholder when the importer has no name', () => {
		render( <RunHeader importer={ { ...importer, name: '' } } /> );
		expect(
			screen.getByRole( 'heading', { level: 2, name: /untitled/i } )
		).toBeInTheDocument();
	} );

	it( 'renders nothing without an importer', () => {
		const { container } = render( <RunHeader importer={ null } /> );
		expect( container ).toBeEmptyDOMElement();
	} );
} );
