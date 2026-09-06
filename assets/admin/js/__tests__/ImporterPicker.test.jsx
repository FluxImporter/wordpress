jest.mock( '../shared/useImporters.js', () => ( {
	__esModule: true,
	useImporters: jest.fn(),
} ) );

import { render, screen } from '@testing-library/react';
import { ImporterPicker } from '../run-import/components/ImporterPicker.jsx';
import { useImporters } from '../shared/useImporters.js';

describe( 'ImporterPicker', () => {
	beforeEach( () => {
		useImporters.mockReset();
	} );

	it( 'shows a loading message while fetching', () => {
		useImporters.mockReturnValue( {
			importers: [],
			isLoading: true,
			error: null,
		} );
		render( <ImporterPicker /> );
		expect( screen.getByText( /loading importers/i ) ).toBeInTheDocument();
	} );

	it( 'shows an alert when loading fails', () => {
		useImporters.mockReturnValue( {
			importers: [],
			isLoading: false,
			error: { code: 'network_error', message: 'offline', status: 0 },
		} );
		render( <ImporterPicker /> );
		expect( screen.getByRole( 'alert' ) ).toHaveTextContent( /offline/i );
	} );

	it( 'points at the wizard when there are no importers', () => {
		useImporters.mockReturnValue( {
			importers: [],
			isLoading: false,
			error: null,
		} );
		render( <ImporterPicker /> );
		expect(
			screen.getByRole( 'link', { name: /create/i } )
		).toHaveAttribute( 'href', 'admin.php?page=flux-importer-create' );
	} );

	it( 'links each importer to its own run page and shows its status', () => {
		useImporters.mockReturnValue( {
			importers: [
				{ id: 'imp-1', name: 'Products', status: 'published' },
				{ id: 'imp-2', name: 'Staff', status: 'draft' },
			],
			isLoading: false,
			error: null,
		} );
		render( <ImporterPicker /> );

		expect(
			screen.getByRole( 'link', { name: /products/i } )
		).toHaveAttribute(
			'href',
			'admin.php?page=flux-importer-run&importer_id=imp-1'
		);
		expect(
			screen.getByRole( 'link', { name: /staff/i } )
		).toHaveAttribute(
			'href',
			'admin.php?page=flux-importer-run&importer_id=imp-2'
		);
		expect( screen.getByText( /^draft$/i ) ).toBeInTheDocument();
	} );
} );
