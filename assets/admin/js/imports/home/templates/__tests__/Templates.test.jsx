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
import { saveJson } from '../api.js';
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

// jsdom's Blob has no text().
function textOf( blob ) {
	return new Promise( ( resolve ) => {
		const reader = new window.FileReader();
		reader.onload = () => resolve( reader.result );
		reader.readAsText( blob );
	} );
}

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
		const blobs = [];
		const created = URL.createObjectURL;
		const revoked = URL.revokeObjectURL;
		URL.createObjectURL = jest.fn( ( blob ) => {
			blobs.push( blob );
			return 'blob:x';
		} );
		URL.revokeObjectURL = jest.fn();
		const clicked = [];
		const click = jest
			.spyOn( window.HTMLAnchorElement.prototype, 'click' )
			.mockImplementation( function () {
				clicked.push( this.download );
			} );
		try {
			render(
				<TemplatesTab
					list={ ready( [ row() ] ) }
					schedules={ SCHEDULES }
				/>
			);

			openMenu( 'Products' );
			fireEvent.click(
				screen.getByRole( 'menuitem', { name: 'Export' } )
			);

			expect( await screen.findByRole( 'status' ) ).toHaveTextContent(
				'Exported Products.'
			);
			expect( apiFetch ).toHaveBeenCalledWith( {
				path: '/flux-importer/v1/templates/t1/export',
			} );
			expect( clicked ).toEqual( [
				'fluximporter-template-products.json',
			] );
			expect( await textOf( blobs[ 0 ] ) ).toBe(
				JSON.stringify( file, null, 2 )
			);
			await waitFor( () =>
				expect( URL.revokeObjectURL ).toHaveBeenCalledWith( 'blob:x' )
			);
		} finally {
			click.mockRestore();
			URL.createObjectURL = created;
			URL.revokeObjectURL = revoked;
		}
	} );

	it( 'revokes the download URL only after the download starts', () => {
		jest.useFakeTimers();
		const created = URL.createObjectURL;
		const revoked = URL.revokeObjectURL;
		URL.createObjectURL = jest.fn( () => 'blob:y' );
		URL.revokeObjectURL = jest.fn();
		const click = jest
			.spyOn( window.HTMLAnchorElement.prototype, 'click' )
			.mockImplementation( () => {} );
		try {
			saveJson( { a: 1 }, 'a.json' );

			// Some browsers lose a download whose URL is revoked at once (EmDash `saveJson`).
			expect( click ).toHaveBeenCalledTimes( 1 );
			expect( URL.revokeObjectURL ).not.toHaveBeenCalled();
			jest.runOnlyPendingTimers();
			expect( URL.revokeObjectURL ).toHaveBeenCalledWith( 'blob:y' );
		} finally {
			click.mockRestore();
			URL.createObjectURL = created;
			URL.revokeObjectURL = revoked;
			jest.useRealTimers();
		}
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
			name: 'Delete Products',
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
			name: 'Delete Products',
		} );
		fireEvent.click(
			within( confirm ).getByRole( 'button', { name: 'Delete template' } )
		);

		expect(
			await within( confirm ).findByRole( 'alert' )
		).toHaveTextContent(
			'Nightly runs this template. Delete or change that schedule first.'
		);
		expect(
			screen.getByRole( 'dialog', { name: 'Delete Products' } )
		).toBeInTheDocument();
	} );

	it( 'sends one delete for a double click on Delete template', async () => {
		let answer;
		apiFetch.mockImplementation(
			() =>
				new Promise( ( resolve ) => {
					answer = resolve;
				} )
		);
		render(
			<TemplatesTab list={ ready( [ row() ] ) } schedules={ SCHEDULES } />
		);

		openMenu( 'Products' );
		fireEvent.click( screen.getByRole( 'menuitem', { name: 'Delete' } ) );
		const confirm = await screen.findByRole( 'dialog', {
			name: 'Delete Products',
		} );
		const button = within( confirm ).getByRole( 'button', {
			name: 'Delete template',
		} );
		fireEvent.click( button );
		fireEvent.click( button );

		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		await waitFor( () =>
			expect( button ).toHaveAttribute( 'aria-disabled', 'true' )
		);
		fireEvent.click( button );
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		answer( { deleted: true } );
		expect( await screen.findByRole( 'status' ) ).toHaveTextContent(
			'Deleted Products.'
		);
		expect( screen.queryByRole( 'alert' ) ).toBeNull();
	} );

	it( 'names two schedules in the plural', async () => {
		apiFetch.mockRejectedValue( {
			code: 'template_in_use',
			message: 'in use',
			data: { status: 409, scheduleIds: [ 's1', 's2' ] },
		} );
		render(
			<TemplatesTab
				list={ ready( [ row() ] ) }
				schedules={ ready( [
					{ id: 's1', name: 'Nightly' },
					{ id: 's2', name: 'Hourly' },
				] ) }
			/>
		);
		openMenu( 'Products' );
		fireEvent.click( screen.getByRole( 'menuitem', { name: 'Delete' } ) );
		const confirm = await screen.findByRole( 'dialog', {
			name: 'Delete Products',
		} );
		fireEvent.click(
			within( confirm ).getByRole( 'button', { name: 'Delete template' } )
		);

		expect(
			await within( confirm ).findByRole( 'alert' )
		).toHaveTextContent(
			'Nightly, Hourly run this template. Delete or change those schedules first.'
		);
	} );

	it( 'announces the same refusal again on a second try', async () => {
		apiFetch.mockRejectedValue( {
			code: 'template_in_use',
			message: 'in use',
			data: { status: 409, scheduleIds: [ 's1' ] },
		} );
		render(
			<TemplatesTab list={ ready( [ row() ] ) } schedules={ SCHEDULES } />
		);
		openMenu( 'Products' );
		fireEvent.click( screen.getByRole( 'menuitem', { name: 'Delete' } ) );
		const confirm = await screen.findByRole( 'dialog', {
			name: 'Delete Products',
		} );
		const button = within( confirm ).getByRole( 'button', {
			name: 'Delete template',
		} );
		fireEvent.click( button );
		const first = await within( confirm ).findByRole( 'alert' );

		fireEvent.click( button );

		// The old alert goes while the retry runs, and a new one is inserted with the answer.
		await waitFor( () => expect( first ).not.toBeInTheDocument() );
		expect(
			await within( confirm ).findByRole( 'alert' )
		).toHaveTextContent(
			'Nightly runs this template. Delete or change that schedule first.'
		);
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'retries a changed template at the revision the server gave, even when the list is not read again', async () => {
		apiFetch
			.mockRejectedValueOnce( {
				code: 'template_changed',
				message: 'Template t1 is at revision 5, not 3; read it again',
				data: { status: 409, revision: 5 },
			} )
			.mockResolvedValueOnce( { deleted: true } );
		// The list's re-read fails: its rows stay as they were, at revision 3.
		const list = ready( [ row() ] );
		render( <TemplatesTab list={ list } schedules={ SCHEDULES } /> );
		openMenu( 'Products' );
		fireEvent.click( screen.getByRole( 'menuitem', { name: 'Delete' } ) );
		const confirm = await screen.findByRole( 'dialog', {
			name: 'Delete Products',
		} );
		const button = within( confirm ).getByRole( 'button', {
			name: 'Delete template',
		} );
		fireEvent.click( button );
		expect(
			await within( confirm ).findByRole( 'alert' )
		).toHaveTextContent( 'Products changed elsewhere.' );
		await waitFor( () =>
			expect( button ).not.toHaveAttribute( 'aria-disabled', 'true' )
		);

		fireEvent.click( button );

		expect( await screen.findByRole( 'status' ) ).toHaveTextContent(
			'Deleted Products.'
		);
		expect( apiFetch ).toHaveBeenLastCalledWith( {
			path: '/flux-importer/v1/templates/t1?revision=5',
			method: 'DELETE',
		} );
	} );

	it( 'puts focus on the refusal when the server refuses the file', async () => {
		apiFetch.mockRejectedValue( {
			code: 'invalid_file',
			message: 'The file is not a Flux Importer template file',
			data: { status: 400 },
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
		fireEvent.change( dialog.querySelector( 'input[type="file"]' ), {
			target: { files: [ new File( [ '{}' ], 'x.json' ) ] },
		} );
		const importButton = within( dialog ).getByRole( 'button', {
			name: 'Import',
		} );
		await waitFor( () => expect( importButton ).toBeEnabled() );
		importButton.focus();
		fireEvent.click( importButton );

		const alert = await within( dialog ).findByRole( 'alert' );
		expect( alert ).toHaveTextContent(
			'The file is not a Flux Importer template file'
		);
		await waitFor( () => expect( alert ).toHaveFocus() );
	} );

	it( 'reads the same file again when it is chosen again', async () => {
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
		const cleared = jest.fn();
		Object.defineProperty( input, 'value', {
			configurable: true,
			get: () => '',
			set: cleared,
		} );

		fireEvent.change( input, {
			target: { files: [ new File( [ 'not json' ], 'x.json' ) ] },
		} );

		expect(
			await within( dialog ).findByText( 'This file is not JSON.' )
		).toBeVisible();
		// A file input fires change only when its selection changes: clearing it lets the
		// same path, fixed on disk, be chosen again.
		expect( cleared ).toHaveBeenCalledWith( '' );
	} );

	it( 'points a template that needs re-mapping into the wizard', () => {
		render(
			<TemplatesTab
				list={ ready( [ row( { needsRemap: true, target: null } ) ] ) }
				schedules={ SCHEDULES }
			/>
		);

		expect(
			screen.getByText(
				"It can't run until its target and fields are mapped to WordPress.",
				{ exact: false }
			)
		).toBeVisible();
		expect(
			screen.getByRole( 'link', { name: 'Re-map it in the wizard' } )
		).toHaveAttribute(
			'href',
			'admin.php?page=flux-importer&view=new&template=t1'
		);
		expect(
			screen.queryByRole( 'link', { name: 'Use Products' } )
		).toBeNull();
	} );

	it( 'opens a runnable template in the wizard with Use', () => {
		render(
			<TemplatesTab list={ ready( [ row() ] ) } schedules={ SCHEDULES } />
		);

		expect(
			screen.getByRole( 'link', { name: 'Use Products' } )
		).toHaveAttribute(
			'href',
			'admin.php?page=flux-importer&view=new&template=t1'
		);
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
