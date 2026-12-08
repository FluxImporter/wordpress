import { fireEvent, render, screen } from '@testing-library/react';
import { useState } from '@wordpress/element';
import {
	credentialNameFor,
	fieldOfMessage,
	initialValues,
	numberOf,
	providerReady,
	providerSave,
	ProviderFields,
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
