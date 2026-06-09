jest.mock( '../shared/useImporters.js', () => ( {
	__esModule: true,
	useImporters: jest.fn(),
} ) );

import { render, screen } from '@testing-library/react';
import { useImporters } from '../shared/useImporters.js';
import { MainPage } from '../main/MainPage.jsx';

describe( 'MainPage', () => {
	it( 'shows a loading state', () => {
		useImporters.mockReturnValue( {
			importers: [],
			isLoading: true,
			error: null,
			deleteImporter: jest.fn(),
		} );
		render( <MainPage /> );
		expect( screen.getByText( /loading/i ) ).toBeInTheDocument();
	} );

	it( 'shows an error state with the message', () => {
		useImporters.mockReturnValue( {
			importers: [],
			isLoading: false,
			error: { code: 'fail', message: 'boom', status: 500 },
			deleteImporter: jest.fn(),
		} );
		render( <MainPage /> );
		expect( screen.getByText( /boom/i ) ).toBeInTheDocument();
	} );

	it( 'shows the empty state with zero importers', () => {
		useImporters.mockReturnValue( {
			importers: [],
			isLoading: false,
			error: null,
			deleteImporter: jest.fn(),
		} );
		render( <MainPage /> );
		expect( screen.getByText( /no importers/i ) ).toBeInTheDocument();
	} );

	it( 'shows the page header on every state', () => {
		useImporters.mockReturnValue( {
			importers: [],
			isLoading: true,
			error: null,
			deleteImporter: jest.fn(),
		} );
		render( <MainPage /> );
		expect(
			screen.getByRole( 'heading', { level: 1, name: /flux importer/i } )
		).toBeInTheDocument();
	} );
} );
