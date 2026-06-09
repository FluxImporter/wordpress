jest.mock( '@wordpress/data', () => ( {
	__esModule: true,
	useDispatch: () => ( {
		createSuccessNotice: jest.fn(),
		createErrorNotice: jest.fn(),
	} ),
} ) );
jest.mock( '@wordpress/notices', () => ( {
	__esModule: true,
	store: 'notices',
} ) );
jest.mock( '../shared/useImporters.js', () => ( {
	__esModule: true,
	useImporters: jest.fn(),
} ) );

import { render, screen, fireEvent, within } from '@testing-library/react';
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

	it( 'opens the delete dialog when a row Delete button is clicked, and calls deleteImporter on confirm', async () => {
		const deleteImporter = jest.fn().mockResolvedValue( undefined );
		useImporters.mockReturnValue( {
			importers: [
				{
					id: 'imp-1',
					name: 'Products',
					source_type: 'api',
					entity_type: 'post',
					status: 'published',
				},
			],
			isLoading: false,
			error: null,
			deleteImporter,
			refetch: jest.fn(),
		} );

		render( <MainPage /> );

		fireEvent.click( screen.getByRole( 'button', { name: /delete/i } ) );
		const dialog = screen.getByRole( 'dialog' );
		fireEvent.change( within( dialog ).getByRole( 'textbox' ), {
			target: { value: 'Products' },
		} );
		fireEvent.click(
			within( dialog ).getByRole( 'button', { name: /^delete$/i } )
		);

		expect( deleteImporter ).toHaveBeenCalledWith( 'imp-1' );
	} );
} );
