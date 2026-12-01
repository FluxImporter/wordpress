jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import {
	fireEvent,
	render,
	screen,
	waitFor,
	within,
} from '@testing-library/react';
import { TemplatesTab } from '../TemplatesTab.jsx';

function ready( items = [] ) {
	return {
		status: 'ready',
		items,
		total: items.length,
		error: null,
		retry: jest.fn(),
		refresh: jest.fn(),
	};
}

function row( fields = {} ) {
	return {
		id: 't1',
		name: 'Products',
		description: 'Shop CSV',
		revision: 3,
		format: 'csv',
		target: { entity: 'post', postType: 'product' },
		needsRemap: false,
		updatedAt: '2026-11-20 10:02:00',
		...fields,
	};
}

const SCHEDULES = ready( [ { id: 's1', name: 'Nightly' } ] );

function openMenu( name ) {
	fireEvent.click(
		screen.getByRole( 'button', { name: `Actions for ${ name }` } )
	);
}

beforeEach( () => {
	apiFetch.mockReset();
} );

describe( 'Templates tab', () => {
	it( 'lists each template with its target, revision and last change', () => {
		render(
			<TemplatesTab
				list={ ready( [
					row(),
					row( {
						id: 't2',
						name: 'From EmDash',
						description: '',
						target: null,
						needsRemap: true,
						revision: 1,
					} ),
				] ) }
				schedules={ SCHEDULES }
			/>
		);

		expect(
			document.querySelector( '.flux-imports-summary' )
		).toHaveTextContent(
			'2 templates · 1 needs re-mapping · saved mappings you can reuse or share'
		);
		const rows = screen.getAllByRole( 'row' ).slice( 1 );
		expect(
			within( rows[ 0 ] ).getByText( 'Posts · product' )
		).toBeVisible();
		expect( within( rows[ 0 ] ).getByText( 'Shop CSV' ) ).toBeVisible();
		expect( within( rows[ 0 ] ).getByText( '3' ) ).toBeVisible();
		// The stored UTC time reads as UTC, not as the browser's local time.
		expect( rows[ 0 ].querySelector( 'time' ) ).toHaveAttribute(
			'datetime',
			'2026-11-20T10:02:00.000Z'
		);
		expect(
			within( rows[ 0 ] ).queryByText( 'Needs re-mapping' )
		).toBeNull();
		expect(
			within( rows[ 1 ] ).getByText( 'Needs re-mapping' )
		).toBeVisible();
		expect(
			within( rows[ 1 ] ).getByText(
				'Choose a target and where each field goes before it runs.'
			)
		).toBeVisible();
		expect(
			within( rows[ 1 ] ).getByText( 'No target yet' )
		).toBeVisible();
		expect(
			within( rows[ 1 ] ).getByText( 'No description' )
		).toBeVisible();
	} );

	it( 'exports a template as its file', async () => {
		const file = { format: 'fluximporter.template', name: 'Products' };
		apiFetch.mockResolvedValue( {
			filename: 'fluximporter-template-products.json',
			file,
		} );
		global.URL.createObjectURL = jest.fn( () => 'blob:x' );
		global.URL.revokeObjectURL = jest.fn();
		const clicked = [];
		const click = jest
			.spyOn( window.HTMLAnchorElement.prototype, 'click' )
			.mockImplementation( function () {
				clicked.push( this.download );
			} );
		render(
			<TemplatesTab list={ ready( [ row() ] ) } schedules={ SCHEDULES } />
		);

		openMenu( 'Products' );
		fireEvent.click( screen.getByRole( 'menuitem', { name: 'Export' } ) );

		expect( await screen.findByRole( 'status' ) ).toHaveTextContent(
			'Exported Products.'
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/templates/t1/export',
		} );
		expect( clicked ).toEqual( [ 'fluximporter-template-products.json' ] );
		click.mockRestore();
	} );

	it( 'imports a file and says when it needs re-mapping', async () => {
		apiFetch.mockResolvedValue( {
			template: { id: 't9', name: 'Posts from CSV', needsRemap: true },
			check: { problems: [], warnings: [] },
		} );
		const list = ready( [ row() ] );
		render( <TemplatesTab list={ list } schedules={ SCHEDULES } /> );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Import a template' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Import a template',
		} );
		const importButton = within( dialog ).getByRole( 'button', {
			name: 'Import',
		} );
		expect( importButton ).toBeDisabled();
		const input = dialog.querySelector( 'input[type="file"]' );
		const json =
			'{"format":"fluximporter.template","name":"Posts from CSV"}';
		fireEvent.change( input, {
			target: {
				files: [
					new File( [ json ], 'posts.json', {
						type: 'application/json',
					} ),
				],
			},
		} );
		expect(
			await within( dialog ).findByText( 'Chosen file: posts.json' )
		).toBeVisible();
		await waitFor( () => expect( importButton ).toBeEnabled() );
		fireEvent.click( importButton );

		expect( await screen.findByRole( 'status' ) ).toHaveTextContent(
			'Imported Posts from CSV. It needs re-mapping before it runs.'
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/templates/import',
			method: 'POST',
			data: { file: JSON.parse( json ) },
		} );
		expect( list.refresh ).toHaveBeenCalled();
		expect(
			screen.queryByRole( 'dialog', { name: 'Import a template' } )
		).toBeNull();
	} );

	it( 'refuses a file that is not JSON before any request, and shows a name clash', async () => {
		apiFetch.mockRejectedValue( {
			code: 'name_taken',
			message: 'A template named "Products" already exists',
			data: { status: 409 },
		} );
		render(
			<TemplatesTab list={ ready( [ row() ] ) } schedules={ SCHEDULES } />
		);
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Import a template' } )
		);
		const dialog = await screen.findByRole( 'dialog', {
			name: 'Import a template',
		} );
		const input = dialog.querySelector( 'input[type="file"]' );

		fireEvent.change( input, {
			target: { files: [ new File( [ 'not json' ], 'x.json' ) ] },
		} );
		expect(
			await within( dialog ).findByText( 'This file is not JSON.' )
		).toBeVisible();
		expect( apiFetch ).not.toHaveBeenCalled();

		fireEvent.change( input, {
			target: { files: [ new File( [ '{}' ], 'products.json' ) ] },
		} );
		const importButton = within( dialog ).getByRole( 'button', {
			name: 'Import',
		} );
		await waitFor( () => expect( importButton ).toBeEnabled() );
		fireEvent.click( importButton );

		const alert = await within( dialog ).findByRole( 'alert' );
		expect( alert ).toHaveTextContent(
			'A template named "Products" already exists'
		);
		const name = within( dialog ).getByLabelText( 'New name (optional)' );
		await waitFor( () => expect( name ).toHaveFocus() );
		expect( name ).toHaveAttribute( 'aria-invalid', 'true' );
	} );

	it( 'deletes a template at its revision after asking', async () => {
		apiFetch.mockResolvedValue( { deleted: true } );
		const list = ready( [ row() ] );
		render( <TemplatesTab list={ list } schedules={ SCHEDULES } /> );

		openMenu( 'Products' );
		fireEvent.click( screen.getByRole( 'menuitem', { name: 'Delete' } ) );
		const confirm = await screen.findByRole( 'dialog', {
			name: 'Delete Products?',
		} );
		fireEvent.click(
			within( confirm ).getByRole( 'button', { name: 'Delete template' } )
		);

		expect( await screen.findByRole( 'status' ) ).toHaveTextContent(
			'Deleted Products.'
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: '/flux-importer/v1/templates/t1?revision=3',
			method: 'DELETE',
		} );
		expect( list.refresh ).toHaveBeenCalled();
		await waitFor( () =>
			expect(
				screen.getByRole( 'button', { name: 'Import a template' } )
			).toHaveFocus()
		);
	} );

	it( 'keeps the delete confirm open and names the schedules that use the template', async () => {
		apiFetch.mockRejectedValue( {
			code: 'template_in_use',
			message:
				'Template Products is used by schedule(s) Nightly; delete or change them first',
			data: { status: 409, scheduleIds: [ 's1' ] },
		} );
		render(
			<TemplatesTab list={ ready( [ row() ] ) } schedules={ SCHEDULES } />
		);

		openMenu( 'Products' );
		fireEvent.click( screen.getByRole( 'menuitem', { name: 'Delete' } ) );
		const confirm = await screen.findByRole( 'dialog', {
			name: 'Delete Products?',
		} );
		fireEvent.click(
			within( confirm ).getByRole( 'button', { name: 'Delete template' } )
		);

		expect(
			await within( confirm ).findByRole( 'alert' )
		).toHaveTextContent(
			'Nightly run this template. Delete or change those schedules first.'
		);
		expect(
			screen.getByRole( 'dialog', { name: 'Delete Products?' } )
		).toBeInTheDocument();
	} );

	it( 'offers Import a template with no templates yet', () => {
		render( <TemplatesTab list={ ready() } schedules={ SCHEDULES } /> );

		expect(
			screen.getByRole( 'heading', { name: 'No templates yet' } )
		).toBeInTheDocument();
		expect(
			screen.getByRole( 'button', { name: 'Import a template' } )
		).toBeInTheDocument();
	} );
} );
