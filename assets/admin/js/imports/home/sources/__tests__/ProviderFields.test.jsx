jest.mock( '@wordpress/api-fetch', () => ( {
	__esModule: true,
	default: jest.fn(),
} ) );

import apiFetch from '@wordpress/api-fetch';
import { fireEvent, render, screen, waitFor } from '@testing-library/react';
import { useState } from '@wordpress/element';
import {
	credentialNameFor,
	credentialsFor,
	fieldOfMessage,
	initialValues,
	numberOf,
	pickerRequest,
	providerReady,
	providerSave,
	ProviderFields,
	withDraftModeHelp,
} from '../ProviderFields.jsx';

/** A form with every field type, as a provider's `form()` gives it through `sources/kinds`. */
const FORM = {
	label: 'Test files',
	notice: 'Test files are sent in clear text.',
	fields: [
		{
			name: 'host',
			label: 'Host',
			type: 'text',
			required: true,
			help: 'A host name, without scheme.',
		},
		{ name: 'port', label: 'Port', type: 'number', default: 2121 },
		{
			name: 'passive',
			label: 'Passive mode',
			type: 'boolean',
			default: true,
			help: 'Turn it off for active mode.',
		},
		{ name: 'ca', label: 'Extra CA certificates', type: 'textarea' },
		{ name: 'password', label: 'Password', type: 'secret', required: true },
		{ name: 'privateKey', label: 'Private key', type: 'secret-textarea' },
		{ name: 'hostKey', label: 'Host key', type: 'text', readOnly: true },
	],
};

const STORED = {
	host: 'files.example.com',
	port: 2121,
	passive: true,
	hostKey: 'SHA256:abc',
	credentials: { password: 'files-password', privateKey: 'files-key' },
};

let latest;

/**
 * The fields with their values kept in state, as the source dialog keeps them.
 *
 * @param {Object} props
 * @param {Object} [props.stored] The saved config.
 * @param {Object} [props.errors] Messages by field.
 * @return {JSX.Element} The fields.
 */
function Harness( { stored, errors } ) {
	const [ values, setValues ] = useState( () =>
		initialValues( FORM, stored )
	);
	latest = values;
	return (
		<ProviderFields
			form={ FORM }
			values={ values }
			stored={ stored }
			errors={ errors }
			onChange={ setValues }
		/>
	);
}

describe( 'ProviderFields', () => {
	it( 'renders the notice and each field type with its label and help', () => {
		render( <Harness /> );

		expect(
			screen.getByText( 'Test files are sent in clear text.' )
		).toBeInTheDocument();
		const host = screen.getByLabelText( 'Host (required)' );
		expect( host ).toHaveAttribute( 'type', 'text' );
		expect(
			screen.getByText( 'A host name, without scheme.' )
		).toBeInTheDocument();
		const port = screen.getByLabelText( 'Port' );
		// Text with a numeric keyboard, so "abc" is seen and refused rather than read as empty.
		expect( port ).toHaveAttribute( 'inputmode', 'numeric' );
		expect( port ).toHaveValue( '2121' );
		const passive = screen.getByLabelText( 'Passive mode' );
		expect( passive ).toHaveAttribute( 'type', 'checkbox' );
		expect( passive ).toBeChecked();
		expect( screen.getByLabelText( 'Extra CA certificates' ).tagName ).toBe(
			'TEXTAREA'
		);
		expect(
			screen.getByLabelText( 'Password (required)' )
		).toHaveAttribute( 'type', 'password' );
		expect( screen.getByLabelText( 'Private key' ).tagName ).toBe(
			'TEXTAREA'
		);
		// A read-only value before the first fetch: nothing to show and nothing to forget.
		expect( screen.getByText( 'Host key' ) ).toBeInTheDocument();
		expect( screen.getByText( 'None yet.' ) ).toBeInTheDocument();
		expect(
			screen.queryByRole( 'textbox', { name: /Host key/ } )
		).toBeNull();
		expect( screen.queryByRole( 'button', { name: /Forget/ } ) ).toBeNull();

		fireEvent.change( host, { target: { value: 'files.example.com' } } );
		fireEvent.click( passive );
		expect( latest.fields ).toMatchObject( {
			host: 'files.example.com',
			port: '2121',
			passive: false,
		} );
	} );

	it( 'never echoes a saved secret: it says Saved, with Replace', () => {
		const { container } = render( <Harness stored={ STORED } /> );

		expect( screen.queryByLabelText( 'Password (required)' ) ).toBeNull();
		expect( screen.getAllByText( 'Saved' ) ).toHaveLength( 2 );
		expect( container ).not.toHaveTextContent( 'files-password' );
		expect( container ).not.toHaveTextContent( 'files-key' );
		for ( const input of container.querySelectorAll(
			'input[type=password], textarea'
		) ) {
			expect( input.value ).toBe( '' );
		}

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Replace the saved Password' } )
		);
		const password = screen.getByLabelText( 'Password (required)' );
		expect( password ).toHaveAttribute( 'type', 'password' );
		expect( password ).toHaveValue( '' );
		fireEvent.change( password, { target: { value: 'n3w-pa55' } } );
		expect( latest.secrets.password ).toBe( 'n3w-pa55' );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Keep the saved Password' } )
		);
		expect( latest.secrets.password ).toBe( '' );
		expect( screen.queryByLabelText( 'Password (required)' ) ).toBeNull();

		// A secret the source can go without can be removed; a required one only replaced.
		expect(
			screen.queryByRole( 'button', {
				name: 'Remove the saved Password',
			} )
		).toBeNull();
		fireEvent.click(
			screen.getByRole( 'button', {
				name: 'Remove the saved Private key',
			} )
		);
		expect(
			screen.getByText( 'Removed when you save.' )
		).toBeInTheDocument();
		expect( latest.cleared ).toEqual( [ 'privateKey' ] );
	} );

	it.each( [ '22.5', '1e3', '0x16', 'abc' ] )(
		'refuses %s as a number',
		( typed ) => {
			render( <Harness /> );

			const port = screen.getByLabelText( 'Port' );
			fireEvent.change( port, { target: { value: typed } } );

			expect(
				screen.getByText( 'Enter a whole number.' )
			).toBeInTheDocument();
			expect( port ).toHaveAttribute( 'aria-invalid', 'true' );
			expect( numberOf( typed ) ).toBeNaN();
			expect(
				providerReady(
					FORM,
					{
						...initialValues( FORM ),
						fields: {
							...initialValues( FORM ).fields,
							host: 'h',
							port: typed,
						},
						secrets: { password: 'p' },
					},
					undefined
				)
			).toBe( false );
		}
	);

	it( 'takes a whole number', () => {
		render( <Harness /> );

		fireEvent.change( screen.getByLabelText( 'Port' ), {
			target: { value: '22' },
		} );

		expect( screen.queryByText( 'Enter a whole number.' ) ).toBeNull();
		expect( numberOf( ' 22 ' ) ).toBe( 22 );
	} );

	it( 'shows a read-only value with Forget, which clears it', () => {
		render( <Harness stored={ STORED } /> );

		expect( screen.getByText( 'SHA256:abc' ) ).toBeInTheDocument();
		fireEvent.click(
			screen.getByRole( 'button', { name: 'Forget Host key' } )
		);

		expect(
			screen.getByText( 'Cleared when you save.' )
		).toBeInTheDocument();
		const { config } = providerSave( FORM, latest, {
			sourceName: 'Files',
			source: { id: 's1', config: STORED },
			credentials: [],
			sources: [],
		} );
		expect( config ).not.toHaveProperty( 'hostKey' );

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Keep Host key' } )
		);
		expect( screen.getByText( 'SHA256:abc' ) ).toBeInTheDocument();
	} );

	it( 'shows a server message next to the field it names', () => {
		const message = 'The Test files "port" must be from 1 to 65535';
		render(
			<Harness
				errors={ { [ fieldOfMessage( FORM, message ) ]: message } }
			/>
		);

		expect( fieldOfMessage( FORM, message ) ).toBe( 'port' );
		expect( fieldOfMessage( FORM, 'Something else broke' ) ).toBeNull();
		expect( screen.getByLabelText( 'Port' ) ).toHaveAttribute(
			'aria-invalid',
			'true'
		);
		expect( screen.getByText( message ) ).toBeInTheDocument();
	} );
} );

describe( 'providerSave', () => {
	const values = ( over = {} ) => ( {
		...initialValues( FORM ),
		fields: {
			...initialValues( FORM ).fields,
			host: ' files.example.com ',
		},
		secrets: { password: 'pa55' },
		...over,
	} );

	it( 'writes a new source with its secrets named, never in the config', () => {
		const { config, writes } = providerSave( FORM, values(), {
			sourceName: 'Shop Feed',
			credentials: [ { name: 'shop-feed-password', kind: 'secret' } ],
			sources: [],
		} );

		expect( config ).toEqual( {
			host: 'files.example.com',
			port: 2121,
			passive: true,
			credentials: { password: 'shop-feed-password-2' },
		} );
		expect( writes ).toEqual( [
			{ name: 'shop-feed-password-2', value: 'pa55', created: true },
		] );
		expect( JSON.stringify( config ) ).not.toContain( 'pa55' );
	} );

	it( 'replaces its own secret in place and keeps one left blank', () => {
		const { config, writes } = providerSave(
			FORM,
			{ ...initialValues( FORM, STORED ), secrets: { password: 'n3w' } },
			{
				sourceName: 'Files',
				source: { id: 's1', config: STORED },
				credentials: [
					{ name: 'files-password', kind: 'secret' },
					{ name: 'files-key', kind: 'secret' },
				],
				sources: [ { id: 's1', config: STORED } ],
			}
		);

		expect( writes ).toEqual( [
			{ name: 'files-password', value: 'n3w', created: false },
		] );
		expect( config.credentials ).toEqual( {
			password: 'files-password',
			privateKey: 'files-key',
		} );
		expect( config.hostKey ).toBe( 'SHA256:abc' );
	} );

	it( 'drops the read-only values when the host changes', () => {
		const changed = initialValues( FORM, STORED );
		changed.fields.host = 'other.example.com';

		const { config } = providerSave( FORM, changed, {
			sourceName: 'Files',
			source: { id: 's1', config: STORED },
			credentials: [],
			sources: [],
		} );

		expect( config.host ).toBe( 'other.example.com' );
		expect( config ).not.toHaveProperty( 'hostKey' );
	} );

	it( 'names credentials within the server rule', () => {
		const taken = new Set( [ 'x'.repeat( 40 ) + '-password' ] );
		const name = credentialNameFor( 'X'.repeat( 80 ), 'password', taken );

		expect( name ).toMatch( /^[a-z0-9-]{1,64}$/ );
		expect( name ).toBe( 'x'.repeat( 40 ) + '-password-2' );
		expect( credentialNameFor( 'Café ÀÖ', 'privateKey', new Set() ) ).toBe(
			'cafe-ao-privatekey'
		);
	} );
} );

describe( 'choice fields', () => {
	const BASES = 'flux-importer-pro/v1/airtable/bases';
	const CHOICE_FORM = {
		label: 'Airtable',
		fields: [
			{ name: 'token', label: 'Token', type: 'secret', required: true },
			{
				name: 'base',
				label: 'Base',
				type: 'choice',
				required: true,
				choices: { route: BASES, after: [ 'token' ] },
			},
		],
	};
	const ROWS_FORM = {
		label: 'Google Sheets',
		fields: [
			{ name: 'spreadsheet', label: 'Spreadsheet', type: 'text' },
			{
				name: 'headerRow',
				label: 'Header row',
				type: 'choice',
				default: 1,
				choices: {
					route: 'flux-importer-pro/v1/google-sheets/rows',
					after: [ 'spreadsheet' ],
					valueType: 'number',
				},
			},
		],
	};

	let current;

	/**
	 * A form's fields with their values kept in state.
	 *
	 * @param {Object} props
	 * @param {Object} props.form     The form.
	 * @param {Object} [props.stored] The saved config.
	 * @return {JSX.Element} The fields.
	 */
	function ChoiceHarness( { form, stored } ) {
		const [ values, setValues ] = useState( () =>
			initialValues( form, stored )
		);
		current = values;
		return (
			<ProviderFields
				form={ form }
				values={ values }
				stored={ stored }
				onChange={ setValues }
			/>
		);
	}

	beforeEach( () => {
		apiFetch.mockReset();
	} );

	it( 'asks the choice route once its after fields and secret have values, and lists the items', async () => {
		apiFetch.mockResolvedValue( {
			items: [
				{ value: 'appA', label: 'Shop' },
				{ value: 'appB', label: 'Blog' },
			],
			notice: 'Only the bases the token can read are listed.',
		} );
		render( <ChoiceHarness form={ CHOICE_FORM } /> );

		// Disabled, and described by the field it waits for (connectors.md §2.8).
		expect(
			screen.getByText( 'Fill in Token first.' )
		).toBeInTheDocument();
		expect( screen.getByLabelText( 'Base (required)' ) ).toBeDisabled();
		expect( apiFetch ).not.toHaveBeenCalled();

		fireEvent.change( screen.getByLabelText( 'Token (required)' ), {
			target: { value: 'pat123' },
		} );

		await waitFor( () =>
			expect(
				screen.getByRole( 'option', { name: 'Shop' } )
			).toBeVisible()
		);
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: BASES,
			method: 'POST',
			data: { config: {}, secrets: { token: 'pat123' } },
			signal: expect.anything(),
		} );
		expect(
			screen.getByText( 'Only the bases the token can read are listed.' )
		).toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( 'Base (required)' ), {
			target: { value: 'appB' },
		} );
		expect( current.fields.base ).toBe( 'appB' );
		// Choosing an item doesn't ask again.
		expect( apiFetch ).toHaveBeenCalledTimes( 1 );
		const { config } = providerSave( CHOICE_FORM, current, {
			sourceName: 'Shop',
			credentials: [],
			sources: [],
		} );
		expect( config ).toEqual( {
			base: 'appB',
			credentials: { token: 'shop-token' },
		} );
	} );

	it( 'sends a stored secret by its credential name, and keeps a stored value the route no longer lists', async () => {
		apiFetch.mockResolvedValue( {
			items: [ { value: 'appA', label: 'Shop' } ],
		} );
		render(
			<ChoiceHarness
				form={ CHOICE_FORM }
				stored={ {
					base: 'appGone',
					credentials: { token: 'shop-token' },
				} }
			/>
		);

		await waitFor( () =>
			expect(
				screen.getByRole( 'option', { name: 'appGone (not found)' } )
			).toBeInTheDocument()
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: BASES,
			method: 'POST',
			data: {
				config: {},
				credentials: { token: 'shop-token' },
				secrets: {},
			},
			signal: expect.anything(),
		} );
		expect( screen.getByLabelText( 'Base (required)' ) ).toHaveValue(
			'appGone'
		);
	} );

	it( 'shows the route’s error message next to the field', async () => {
		apiFetch.mockRejectedValue( {
			code: 'AUTH_FAILED',
			message: 'Airtable refused the token: check its scopes.',
		} );
		render(
			<ChoiceHarness
				form={ CHOICE_FORM }
				stored={ { credentials: { token: 'shop-token' } } }
			/>
		);

		expect(
			await screen.findByText(
				'Airtable refused the token: check its scopes.'
			)
		).toBeInTheDocument();
	} );

	it( 'stores a number choice as a number', async () => {
		apiFetch.mockResolvedValue( {
			items: [
				{ value: 1, label: 'Row 1: Name, Price' },
				{ value: 3, label: 'Row 3: SKU, Name, Price' },
			],
		} );
		render( <ChoiceHarness form={ ROWS_FORM } /> );
		fireEvent.change( screen.getByLabelText( 'Spreadsheet' ), {
			target: { value: '1AbC' },
		} );
		await waitFor( () =>
			expect(
				screen.getByRole( 'option', {
					name: 'Row 3: SKU, Name, Price',
				} )
			).toBeInTheDocument()
		);
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: 'flux-importer-pro/v1/google-sheets/rows',
			method: 'POST',
			data: { config: { spreadsheet: '1AbC' }, secrets: {} },
			signal: expect.anything(),
		} );

		fireEvent.change( screen.getByLabelText( 'Header row' ), {
			target: { value: '3' },
		} );

		const { config } = providerSave( ROWS_FORM, current, {
			sourceName: 'Sheet',
			credentials: [],
			sources: [],
		} );
		expect( config ).toEqual( { spreadsheet: '1AbC', headerRow: 3 } );
	} );

	const VIEW_FORM = {
		label: 'Airtable',
		fields: [
			{ name: 'token', label: 'Token', type: 'secret', required: true },
			{
				name: 'view',
				label: 'View',
				type: 'choice',
				choices: {
					route: 'flux-importer-pro/v1/airtable/views',
					after: [ 'token', 'table' ],
				},
			},
			{ name: 'table', label: 'Table', type: 'text' },
			{ name: 'filter', label: 'Filter', type: 'text' },
		],
	};
	const VIEWS = {
		items: [
			{ value: '', label: 'All records' },
			{ value: 'viwA', label: 'Grid view' },
		],
	};

	it( 'shows the item for an empty value, such as All records, as chosen', async () => {
		apiFetch.mockResolvedValue( VIEWS );
		render(
			<ChoiceHarness
				form={ VIEW_FORM }
				stored={ {
					table: 'Products',
					view: 'viwA',
					credentials: { token: 'shop-token' },
				} }
			/>
		);
		const view = screen.getByLabelText( 'View' );
		await waitFor( () =>
			expect(
				screen.getByRole( 'option', { name: 'All records' } )
			).toBeInTheDocument()
		);
		expect( view ).toHaveValue( 'viwA' );

		fireEvent.change( view, { target: { value: '' } } );

		expect( current.fields.view ).toBe( '' );
		expect( view ).toHaveValue( '' );
		expect(
			screen.getByRole( 'option', { name: 'All records' } ).selected
		).toBe( true );
		expect(
			screen.queryByRole( 'option', { name: 'Choose…' } )
		).not.toBeInTheDocument();
	} );

	it( 'shows All records as chosen when an edited source has no view', async () => {
		apiFetch.mockResolvedValue( VIEWS );
		render(
			<ChoiceHarness
				form={ VIEW_FORM }
				stored={ {
					table: 'Products',
					filter: '{Live}',
					legacy: 'kept',
					credentials: { token: 'shop-token' },
				} }
			/>
		);

		await waitFor( () =>
			expect(
				screen.getByRole( 'option', { name: 'All records' } ).selected
			).toBe( true )
		);
		// The fields before it and those it waits for, wherever they are: not a later field
		// nor a saved key the form doesn't show.
		expect( apiFetch ).toHaveBeenCalledWith( {
			path: 'flux-importer-pro/v1/airtable/views',
			method: 'POST',
			data: {
				config: { table: 'Products' },
				credentials: { token: 'shop-token' },
				secrets: {},
			},
			signal: expect.anything(),
		} );
	} );

	it( 'asks again on Try again after an error, and when a field the request holds changes', async () => {
		apiFetch
			.mockRejectedValueOnce( {
				code: 'UPSTREAM_ERROR',
				message: 'Airtable did not answer.',
			} )
			.mockResolvedValue( {
				items: [ { value: 'appA', label: 'Shop' } ],
			} );
		render( <ChoiceHarness form={ CHOICE_FORM } /> );
		fireEvent.change( screen.getByLabelText( 'Token (required)' ), {
			target: { value: 'pat1' },
		} );
		expect(
			await screen.findByText( 'Airtable did not answer.' )
		).toBeInTheDocument();

		fireEvent.click(
			screen.getByRole( 'button', { name: 'Try again for Base' } )
		);

		await waitFor( () =>
			expect(
				screen.getByRole( 'option', { name: 'Shop' } )
			).toBeInTheDocument()
		);
		expect( apiFetch ).toHaveBeenCalledTimes( 2 );
		expect( apiFetch.mock.calls[ 1 ][ 0 ].data ).toEqual( {
			config: {},
			secrets: { token: 'pat1' },
		} );
		expect(
			screen.queryByText( 'Airtable did not answer.' )
		).not.toBeInTheDocument();
		expect(
			screen.queryByRole( 'button', { name: 'Try again for Base' } )
		).not.toBeInTheDocument();

		fireEvent.change( screen.getByLabelText( 'Token (required)' ), {
			target: { value: 'pat2' },
		} );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 3 ) );
		expect( apiFetch.mock.calls[ 2 ][ 0 ].data.secrets ).toEqual( {
			token: 'pat2',
		} );
	} );

	it( 'aborts a request a newer one replaces', async () => {
		apiFetch.mockImplementation( () => new Promise( () => {} ) );
		render( <ChoiceHarness form={ CHOICE_FORM } /> );
		fireEvent.change( screen.getByLabelText( 'Token (required)' ), {
			target: { value: 'pat1' },
		} );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 1 ) );

		fireEvent.change( screen.getByLabelText( 'Token (required)' ), {
			target: { value: 'pat2' },
		} );

		expect( apiFetch.mock.calls[ 0 ][ 0 ].signal.aborted ).toBe( true );
		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 2 ) );
		expect( apiFetch.mock.calls[ 1 ][ 0 ].signal.aborted ).toBe( false );
	} );

	it( 'says so when the route lists nothing', async () => {
		apiFetch.mockResolvedValue( { items: [] } );
		render(
			<ChoiceHarness
				form={ CHOICE_FORM }
				stored={ { credentials: { token: 'shop-token' } } }
			/>
		);

		expect(
			await screen.findByText( 'Nothing to choose from.' )
		).toBeInTheDocument();
	} );

	const SHEETS_FORM = {
		label: 'Google Sheets',
		fields: [
			{ name: 'spreadsheet', label: 'Spreadsheet', type: 'text' },
			{
				name: 'sheet',
				label: 'Sheet',
				type: 'choice',
				choices: {
					route: 'flux-importer-pro/v1/google-sheets/sheets',
					after: [ 'spreadsheet', [ 'serviceAccountKey', 'apiKey' ] ],
				},
			},
			{
				name: 'serviceAccountKey',
				label: 'Service account key',
				type: 'secret-textarea',
			},
			{ name: 'apiKey', label: 'API key', type: 'secret' },
		],
	};

	it( 'waits for any one of an after list, naming the alternatives', async () => {
		apiFetch.mockResolvedValue( {
			items: [ { value: 'Sheet1', label: 'Sheet1' } ],
		} );
		render( <ChoiceHarness form={ SHEETS_FORM } /> );

		expect(
			screen.getByText(
				'Fill in Spreadsheet and Service account key or API key first.'
			)
		).toBeInTheDocument();
		fireEvent.change( screen.getByLabelText( 'Spreadsheet' ), {
			target: { value: '1AbC' },
		} );
		expect(
			screen.getByText( 'Fill in Service account key or API key first.' )
		).toBeInTheDocument();
		fireEvent.change( screen.getByLabelText( 'API key' ), {
			target: { value: 'AIza1' },
		} );

		await waitFor( () =>
			expect(
				screen.getByRole( 'option', { name: 'Sheet1' } )
			).toBeInTheDocument()
		);
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			config: { spreadsheet: '1AbC' },
			secrets: { apiKey: 'AIza1' },
		} );
	} );

	it( 'joins the entries it waits for with and', () => {
		render(
			<ChoiceHarness
				form={ {
					label: 'Airtable',
					fields: [
						{ name: 'token', label: 'Token', type: 'secret' },
						{ name: 'base', label: 'Base', type: 'text' },
						{ name: 'table', label: 'Table', type: 'text' },
						{
							name: 'view',
							label: 'View',
							type: 'choice',
							choices: {
								route: 'flux-importer-pro/v1/airtable/views',
								after: [ 'token', 'base', 'table' ],
							},
						},
					],
				} }
			/>
		);

		expect(
			screen.getByText( 'Fill in Token, Base and Table first.' )
		).toBeInTheDocument();
	} );

	it( 'counts a stored secret for an after list', async () => {
		apiFetch.mockResolvedValue( { items: [] } );
		render(
			<ChoiceHarness
				form={ SHEETS_FORM }
				stored={ {
					spreadsheet: '1AbC',
					credentials: { serviceAccountKey: 'sheets-sa' },
				} }
			/>
		);

		await waitFor( () => expect( apiFetch ).toHaveBeenCalledTimes( 1 ) );
		expect( apiFetch.mock.calls[ 0 ][ 0 ].data ).toEqual( {
			config: { spreadsheet: '1AbC' },
			credentials: { serviceAccountKey: 'sheets-sa' },
			secrets: {},
		} );
	} );

	it( 'a static choice lists its options without asking a route', () => {
		// GraphQL's paging (connectors.md §2.8, Wave 3): a fixed list.
		const form = {
			label: 'GraphQL',
			fields: [
				{
					name: 'paging',
					label: 'Paging',
					type: 'choice',
					default: 'none',
					choices: {
						options: [
							{ value: 'none', label: 'One request' },
							{ value: 'cursor', label: 'Relay cursor' },
							{ value: 'offset', label: 'Offset' },
						],
					},
				},
				{
					name: 'pageSize',
					label: 'Page size',
					type: 'choice',
					choices: {
						options: [
							{ value: 50, label: '50 a page' },
							{ value: 100, label: '100 a page' },
						],
						valueType: 'number',
					},
				},
			],
		};
		render( <ChoiceHarness form={ form } /> );

		const paging = screen.getByLabelText( 'Paging' );
		expect( paging ).toBeEnabled();
		expect( paging ).toHaveValue( 'none' );
		expect(
			screen.getAllByRole( 'option' ).map( ( o ) => o.textContent )
		).toEqual( [
			'Choose…',
			'One request',
			'Relay cursor',
			'Offset',
			'Choose…',
			'50 a page',
			'100 a page',
		] );
		expect( screen.queryByText( 'Nothing to choose from.' ) ).toBeNull();

		fireEvent.change( paging, { target: { value: 'cursor' } } );
		fireEvent.change( screen.getByLabelText( 'Page size' ), {
			target: { value: '100' },
		} );
		expect( apiFetch ).not.toHaveBeenCalled();
		const { config } = providerSave( form, current, {
			sourceName: 'Shop',
			credentials: [],
			sources: [],
		} );
		expect( config ).toEqual( { paging: 'cursor', pageSize: 100 } );
	} );

	describe( 'with allowOther', () => {
		const BUCKETS = 'flux-importer-pro/v1/s3/buckets';
		const S3_FORM = {
			label: 'S3',
			fields: [
				{
					name: 'secretAccessKey',
					label: 'Secret access key',
					type: 'secret',
					required: true,
				},
				{
					name: 'bucket',
					label: 'Bucket',
					type: 'choice',
					required: true,
					choices: {
						route: BUCKETS,
						after: [ 'secretAccessKey' ],
						allowOther: true,
					},
				},
			],
		};

		it( 'offers Other…, which opens a text box for a value the list lacks', async () => {
			apiFetch.mockResolvedValue( {
				items: [],
				notice: 'This key can’t list buckets. Type the bucket name.',
			} );
			render(
				<ChoiceHarness
					form={ S3_FORM }
					stored={ { credentials: { secretAccessKey: 's3-key' } } }
				/>
			);

			await screen.findByText(
				'This key can’t list buckets. Type the bucket name.'
			);
			expect(
				screen.getByRole( 'option', { name: 'Other…' } )
			).toBeInTheDocument();
			expect( screen.queryByRole( 'textbox' ) ).toBeNull();

			fireEvent.change( screen.getByLabelText( 'Bucket (required)' ), {
				target: {
					value: screen.getByRole( 'option', { name: 'Other…' } )
						.value,
				},
			} );
			const typed = screen.getByRole( 'textbox', {
				name: 'Bucket: other value',
			} );
			fireEvent.change( typed, { target: { value: 'exports.example' } } );
			expect( current.fields.bucket ).toBe( 'exports.example' );
			expect( typed ).toHaveValue( 'exports.example' );
			expect(
				providerReady( S3_FORM, current, {
					credentials: { secretAccessKey: 's3-key' },
				} )
			).toBe( true );
		} );

		it( 'shows a stored value the list lacks as typed, not as not found', async () => {
			apiFetch.mockResolvedValue( {
				items: [ { value: 'listed', label: 'listed' } ],
			} );
			render(
				<ChoiceHarness
					form={ S3_FORM }
					stored={ {
						bucket: 'typed-bucket',
						credentials: { secretAccessKey: 's3-key' },
					} }
				/>
			);

			await waitFor( () =>
				expect(
					screen.getByRole( 'option', { name: 'listed' } )
				).toBeInTheDocument()
			);
			expect(
				screen.queryByRole( 'option', {
					name: 'typed-bucket (not found)',
				} )
			).toBeNull();
			expect(
				screen.getByRole( 'textbox', { name: 'Bucket: other value' } )
			).toHaveValue( 'typed-bucket' );

			// Choosing a listed item closes the text box.
			fireEvent.change( screen.getByLabelText( 'Bucket (required)' ), {
				target: { value: 'listed' },
			} );
			expect( current.fields.bucket ).toBe( 'listed' );
			expect(
				screen.queryByRole( 'textbox', { name: 'Bucket: other value' } )
			).toBeNull();
		} );

		it( 'leaves out a route item whose value is the Other… choice’s own', async () => {
			apiFetch.mockResolvedValue( {
				items: [
					{ value: '\u0000other', label: 'Impostor' },
					{ value: 'listed', label: 'Listed bucket' },
				],
			} );
			render(
				<ChoiceHarness
					form={ S3_FORM }
					stored={ { credentials: { secretAccessKey: 's3-key' } } }
				/>
			);

			await screen.findByRole( 'option', { name: 'Listed bucket' } );
			expect(
				screen.queryByRole( 'option', { name: 'Impostor' } )
			).toBeNull();
			expect(
				screen.getAllByRole( 'option', { name: 'Other…' } )
			).toHaveLength( 1 );
		} );

		it( 'disables the typed value while the select waits for its fields', () => {
			render(
				<ChoiceHarness
					form={ S3_FORM }
					stored={ { bucket: 'typed' } }
				/>
			);

			expect(
				screen.getByLabelText( 'Bucket (required)' )
			).toBeDisabled();
			expect(
				screen.getByRole( 'textbox', { name: 'Bucket: other value' } )
			).toBeDisabled();
		} );

		it( 'keeps a value it lists in the select', async () => {
			apiFetch.mockResolvedValue( {
				items: [ { value: 'listed', label: 'Listed bucket' } ],
			} );
			render(
				<ChoiceHarness
					form={ S3_FORM }
					stored={ {
						bucket: 'listed',
						credentials: { secretAccessKey: 's3-key' },
					} }
				/>
			);

			await waitFor( () =>
				expect(
					screen.getByLabelText( 'Bucket (required)' )
				).toHaveValue( 'listed' )
			);
			expect(
				screen.queryByRole( 'textbox', { name: 'Bucket: other value' } )
			).toBeNull();
		} );
	} );

	it( 'needs a required choice before the source can be saved', () => {
		const values = initialValues( CHOICE_FORM );
		values.secrets.token = 'pat';

		expect( providerReady( CHOICE_FORM, values ) ).toBe( false );
		values.fields.base = 'appA';
		expect( providerReady( CHOICE_FORM, values ) ).toBe( true );
	} );
} );

describe( 'the credential field', () => {
	const SHEETS = {
		label: 'Sheets',
		fields: [
			{
				name: 'account',
				label: 'Google account',
				type: 'credential',
				kinds: [ 'oauth2-code' ],
				profile: 'google',
				required: true,
			},
		],
	};
	const SAVED = [
		{
			name: 'sheets-sign-in',
			kind: 'oauth2-code',
			fields: { profile: 'google', clientId: 'test-client-not-real' },
		},
		{
			name: 'api-sign-in',
			kind: 'oauth2-code',
			fields: { profile: 'generic', clientId: 'test-client-not-real' },
		},
		{
			name: 'shop-client',
			kind: 'oauth2-client',
			fields: { profile: 'shopify', clientId: 'test-client-not-real' },
		},
		{ name: 'feed-key', kind: 'header', header: 'X-Api-Key' },
		{ name: 'sftp-key', kind: 'secret' },
	];

	function Fields( { stored } ) {
		const [ values, setValues ] = useState( () =>
			initialValues( SHEETS, stored )
		);
		latest = values;
		return (
			<ProviderFields
				form={ SHEETS }
				values={ values }
				stored={ stored }
				credentials={ SAVED }
				onChange={ setValues }
			/>
		);
	}

	it( 'the credential field lists only matching credentials', () => {
		render( <Fields /> );
		const select = screen.getByRole( 'combobox', {
			name: 'Google account (required)',
		} );
		const options = Array.from( select.options ).map( ( o ) => o.value );
		expect( options ).toEqual( [ '', 'sheets-sign-in' ] );
		expect(
			screen.getByText( 'Add one under Credentials, below the sources.' )
		).toBeInTheDocument();
		expect( providerReady( SHEETS, latest ) ).toBe( false );

		fireEvent.change( select, { target: { value: 'sheets-sign-in' } } );

		expect( providerReady( SHEETS, latest ) ).toBe( true );
		const { config, writes } = providerSave( SHEETS, latest, {
			sourceName: 'Catalogue',
			credentials: SAVED,
			sources: [],
		} );
		expect( config ).toEqual( {
			credentials: { account: 'sheets-sign-in' },
		} );
		expect( writes ).toEqual( [] );
	} );

	it( 'a field that asks for a profile lists no header or secret, even of a kind it takes', () => {
		const field = {
			...SHEETS.fields[ 0 ],
			kinds: [ 'header', 'secret', 'oauth2-code' ],
		};
		expect( credentialsFor( field, SAVED ).map( ( c ) => c.name ) ).toEqual(
			[ 'sheets-sign-in' ]
		);
		expect(
			credentialsFor( { ...field, profile: undefined }, SAVED ).map(
				( c ) => c.name
			)
		).toEqual( [
			'sheets-sign-in',
			'api-sign-in',
			'feed-key',
			'sftp-key',
		] );
	} );

	it( 'keeps a saved choice, and names one no longer saved', () => {
		render( <Fields stored={ { credentials: { account: 'gone' } } } /> );
		const select = screen.getByRole( 'combobox', {
			name: 'Google account (required)',
		} );
		expect( select.value ).toBe( 'gone' );
		expect(
			screen.getByRole( 'option', { name: 'gone (missing)' } )
		).toBeInTheDocument();
	} );
} );

describe( 'the file field', () => {
	// `connectors.md` §2.8, Wave 5 train 5B: the `wordpress` form's WXR upload.
	const WXR = {
		label: 'WordPress',
		fields: [
			{
				name: 'file',
				label: 'Export file',
				type: 'file',
				accept: [ '.xml' ],
				maxBytes: 1048576,
				required: true,
			},
			{
				name: 'postType',
				label: 'Post type',
				type: 'choice',
				choices: {
					route: 'flux-importer-pro/v1/wordpress/post-types',
					after: [ 'file' ],
				},
			},
		],
	};
	const UPLOADED = {
		uploadId: '0123456789abcdef0123456789abcdef',
		name: 'blog.WordPress.2026-12-01.xml',
		bytes: 48213,
		sha256: 'a'.repeat( 64 ),
	};

	function Fields( { stored, kind = 'wordpress', form = WXR } ) {
		const [ values, setValues ] = useState( () =>
			initialValues( form, stored )
		);
		latest = values;
		return (
			<ProviderFields
				form={ form }
				kind={ kind }
				values={ values }
				stored={ stored }
				onChange={ setValues }
			/>
		);
	}

	const choose = ( name, size = 10 ) => {
		const file = new window.File( [ 'x'.repeat( size ) ], name, {
			type: 'text/xml',
		} );
		fireEvent.change( screen.getByLabelText( 'Export file (required)' ), {
			target: { files: [ file ] },
		} );
		return file;
	};

	beforeEach( () => apiFetch.mockReset() );

	it( 'uploads the file chosen and keeps what the server staged as the value', async () => {
		apiFetch.mockResolvedValueOnce( UPLOADED );
		render( <Fields /> );
		const input = screen.getByLabelText( 'Export file (required)' );
		expect( input ).toHaveAttribute( 'type', 'file' );
		expect( input ).toHaveAttribute( 'accept', '.xml' );
		expect( screen.getByText( /Up to 1 MB\./ ) ).toBeInTheDocument();
		expect( providerReady( WXR, latest ) ).toBe( false );
		expect(
			screen.getByText( 'Fill in Export file first.' )
		).toBeInTheDocument();

		const file = choose( 'blog.WordPress.2026-12-01.XML' );

		await screen.findByText( /blog\.WordPress\.2026-12-01\.xml/ );
		const sent = apiFetch.mock.calls[ 0 ][ 0 ];
		expect( sent.path ).toBe( '/flux-importer/v1/sources/files' );
		expect( sent.method ).toBe( 'POST' );
		expect( sent.body.get( 'kind' ) ).toBe( 'wordpress' );
		expect( sent.body.get( 'field' ) ).toBe( 'file' );
		expect( sent.body.get( 'file' ) ).toBe( file );
		expect( latest.fields.file ).toEqual( UPLOADED );
		expect( providerReady( WXR, latest ) ).toBe( true );
		expect(
			pickerRequest( WXR, WXR.fields[ 1 ], latest, undefined ).config
		).toEqual( { file: UPLOADED } );
		expect(
			providerSave( WXR, latest, {
				sourceName: 'Blog',
				credentials: [],
				sources: [],
			} ).config
		).toEqual( { file: UPLOADED } );
	} );

	it( 'refuses another extension or a file past the limit before sending it', async () => {
		render( <Fields /> );

		choose( 'blog.csv' );
		expect(
			await screen.findByText( 'Choose a file whose name ends in .xml.' )
		).toBeInTheDocument();
		choose( 'big.xml', 1048577 );
		expect(
			await screen.findByText(
				'The file is larger than this site’s upload limit of 1 MB.'
			)
		).toBeInTheDocument();
		expect( apiFetch ).not.toHaveBeenCalled();
		expect( latest.fields.file ).toBeNull();
	} );

	it( 'shows the server’s refusal and keeps the saved upload', async () => {
		apiFetch.mockRejectedValueOnce( {
			code: 'TOO_LARGE',
			message: 'The file is larger than this site’s upload limit of 1 MB',
		} );
		render( <Fields stored={ { file: UPLOADED } } /> );
		expect(
			screen.getByText( /blog\.WordPress\.2026-12-01\.xml/ )
		).toBeInTheDocument();

		choose( 'other.xml' );

		expect(
			await screen.findByText(
				'The file is larger than this site’s upload limit of 1 MB'
			)
		).toBeInTheDocument();
		expect( latest.fields.file ).toEqual( UPLOADED );
		// An edit that keeps the upload doesn't write it again.
		expect(
			providerSave( WXR, latest, {
				sourceName: 'Blog',
				source: { id: 's1', config: { file: UPLOADED } },
				credentials: [],
				sources: [],
			} ).config
		).toEqual( { file: UPLOADED } );
	} );

	it( 'says, for a WordPress export, that it holds the stored content and points at REST mode', () => {
		render( <Fields /> );
		expect(
			screen.getByText(
				'A WordPress export holds each post as it is stored: block markup, unexpanded shortcodes, and line breaks instead of paragraphs in classic posts. For the content as visitors see it, use REST mode.'
			)
		).toBeInTheDocument();
	} );

	it( 'gives another kind’s file field no WordPress note', () => {
		render( <Fields kind="other" /> );
		expect( screen.queryByText( /A WordPress export/ ) ).toBeNull();
	} );
} );

describe( 'saved lists in text fields (connectors.md §2.8)', () => {
	const WORDPRESS = {
		label: 'WordPress',
		fields: [
			{ name: 'site', label: 'Site', type: 'text' },
			{
				name: 'statuses',
				label: 'Statuses',
				type: 'text',
				default: 'publish',
			},
			{ name: 'meta', label: 'Meta keys', type: 'text' },
		],
	};
	const SAVED = {
		mode: 'rest',
		site: 'https://blog.example',
		statuses: [ 'publish', 'private' ],
		meta: [ 'price', 'sku' ],
	};
	let shown;

	/**
	 * The WordPress fields of a saved source, with their values kept in state.
	 *
	 * @return {JSX.Element} The fields.
	 */
	function ListHarness() {
		const [ values, setValues ] = useState( () =>
			initialValues( WORDPRESS, SAVED )
		);
		shown = values;
		return (
			<ProviderFields
				form={ WORDPRESS }
				values={ values }
				stored={ SAVED }
				onChange={ setValues }
			/>
		);
	}

	const save = ( values ) =>
		providerSave( WORDPRESS, values, {
			sourceName: 'Blog',
			source: { id: 's1', config: SAVED },
			credentials: [],
			sources: [],
		} ).config;

	it( 'shows a saved list of strings as text separated by commas, and keeps it unchanged', () => {
		render( <ListHarness /> );

		expect( screen.getByLabelText( 'Statuses' ) ).toHaveValue(
			'publish, private'
		);
		expect( screen.getByLabelText( 'Meta keys' ) ).toHaveValue(
			'price, sku'
		);
		expect( save( shown ) ).toEqual( SAVED );
	} );

	it( 'saves an edited list as a list: typing , draft keeps all three', () => {
		render( <ListHarness /> );

		fireEvent.change( screen.getByLabelText( 'Statuses' ), {
			target: { value: 'publish, private, draft' },
		} );

		expect( shown.fields.statuses ).toBe( 'publish, private, draft' );
		expect( save( shown ) ).toEqual( {
			...SAVED,
			statuses: [ 'publish', 'private', 'draft' ],
		} );
	} );

	it( 'removes a list blanked from a shown one, so the provider’s default applies', () => {
		render( <ListHarness /> );

		fireEvent.change( screen.getByLabelText( 'Meta keys' ), {
			target: { value: '' },
		} );
		const { meta, ...withoutMeta } = SAVED; // eslint-disable-line no-unused-vars
		expect( save( shown ) ).toEqual( withoutMeta );

		fireEvent.change( screen.getByLabelText( 'Statuses' ), {
			target: { value: ' ' },
		} );
		const { statuses, ...withoutLists } = withoutMeta; // eslint-disable-line no-unused-vars
		expect( save( shown ) ).toEqual( withoutLists );
	} );

	it( 'keeps an untouched empty list as saved, and removes it once typed blank (dialog-lists review I1)', () => {
		const empty = { ...SAVED, meta: [] };
		const values = initialValues( WORDPRESS, empty );
		expect( values.fields.meta ).toBe( '' );
		const config = ( v ) =>
			providerSave( WORDPRESS, v, {
				sourceName: 'Blog',
				source: { id: 's1', config: empty },
				credentials: [],
				sources: [],
			} ).config;
		// Pro's parsers always save meta: [], so an untouched field must not look edited.
		expect( config( initialValues( WORDPRESS, empty ) ) ).toEqual( empty );
		values.fields.meta = ' , ';
		const { meta, ...withoutMeta } = SAVED; // eslint-disable-line no-unused-vars
		expect( config( values ) ).toEqual( withoutMeta );
	} );

	it( "doesn't count a comma-only saved-list field as filled for a required field (review M3)", () => {
		const required = {
			label: 'WordPress',
			fields: [
				{
					name: 'statuses',
					label: 'Statuses',
					type: 'text',
					required: true,
				},
			],
		};
		const saved = { statuses: [ 'publish' ] };
		const values = initialValues( required, saved );
		expect( providerReady( required, values, saved ) ).toBe( true );
		values.fields.statuses = ' , ';
		expect( providerReady( required, values, saved ) ).toBe( false );
		values.fields.statuses = 'draft';
		expect( providerReady( required, values, saved ) ).toBe( true );
	} );

	it( 'keeps an unchanged item that holds a comma exactly', () => {
		const commas = { ...SAVED, meta: [ 'a,b', 'c' ] };
		const values = initialValues( WORDPRESS, commas );
		expect( values.fields.meta ).toBe( 'a,b, c' );
		expect(
			providerSave( WORDPRESS, values, {
				sourceName: 'Blog',
				source: { id: 's1', config: commas },
				credentials: [],
				sources: [],
			} ).config
		).toEqual( commas );
	} );

	it( 'drops empty pieces, and leaves new sources and other values to the text rules', () => {
		const edited = initialValues( WORDPRESS, SAVED );
		edited.fields.statuses = ' publish ,, draft , ';
		edited.fields.site = ' https://other.example ';
		expect( save( edited ) ).toEqual( {
			...SAVED,
			site: 'https://other.example',
			statuses: [ 'publish', 'draft' ],
		} );

		const fresh = initialValues( WORDPRESS );
		expect( fresh.fields.statuses ).toBe( 'publish' );
		fresh.fields.meta = 'price, sku';
		expect(
			providerSave( WORDPRESS, fresh, {
				sourceName: 'Blog',
				credentials: [],
				sources: [],
			} ).config
		).toEqual( { statuses: 'publish', meta: 'price, sku' } );

		const odd = { statuses: [ 'publish', 2 ] };
		expect( initialValues( WORDPRESS, odd ).fields.statuses ).toBe( '' );
		expect(
			providerSave( WORDPRESS, initialValues( WORDPRESS, odd ), {
				sourceName: 'Blog',
				source: { id: 's1', config: odd },
				credentials: [],
				sources: [],
			} ).config
		).toEqual( odd );
	} );
} );

describe( 'the draft-mode help line (connectors.md D72)', () => {
	const LINE =
		'Reading drafts? Import them as drafts: publishing puts drafts on your live site.';
	const NOTION = {
		label: 'Notion',
		fields: [
			{
				name: 'archived',
				label: 'Include archived pages',
				type: 'boolean',
			},
		],
	};
	const SANITY = {
		label: 'Sanity',
		fields: [
			{ name: 'project', label: 'Project ID', type: 'text' },
			{
				name: 'perspective',
				label: 'Documents',
				type: 'choice',
				choices: {
					options: [
						{ value: 'published', label: 'Published' },
						{
							value: 'drafts',
							label: 'With drafts (needs a token)',
						},
					],
				},
				help: 'Drafts need a token.',
			},
		],
	};

	it( 'follows the help of the field that sets the kind’s draft mode, in that mode only', () => {
		const form = withDraftModeHelp( SANITY, 'sanity', {
			perspective: 'drafts',
		} );
		expect( form.fields[ 1 ].help ).toBe(
			`Drafts need a token. ${ LINE }`
		);
		expect( form.fields[ 0 ].help ).toBeUndefined();
		expect(
			withDraftModeHelp( SANITY, 'sanity', { perspective: 'published' } )
		).toBe( SANITY );
		expect( withDraftModeHelp( SANITY, 'sanity', {} ) ).toBe( SANITY );
		const notion = withDraftModeHelp( NOTION, 'notion', {
			archived: true,
		} );
		expect( notion.fields[ 0 ].help ).toBe( LINE );
		// Another kind's form is left as it is.
		expect(
			withDraftModeHelp( SANITY, 'airtable', { perspective: 'drafts' } )
		).toBe( SANITY );
		expect( withDraftModeHelp( FORM, 'constructor', {} ) ).toBe( FORM );
	} );

	it( 'shows on the source form once the mode reads drafts', () => {
		function Notion() {
			const [ values, setValues ] = useState( {
				fields: { archived: false },
				secrets: {},
				cleared: [],
			} );
			return (
				<ProviderFields
					form={ NOTION }
					kind="notion"
					values={ values }
					onChange={ setValues }
				/>
			);
		}
		render( <Notion /> );
		expect( screen.queryByText( LINE ) ).toBeNull();

		fireEvent.click( screen.getByLabelText( 'Include archived pages' ) );

		expect( screen.getByText( LINE ) ).toBeInTheDocument();
	} );
} );
