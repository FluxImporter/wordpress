import {
	Button,
	CheckboxControl,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { credentialsOf } from './display.js';

/**
 * A provider's form in the source dialog (EmDash `admin/home/sources/ProviderFields.tsx`): the
 * form comes from `sources/kinds`, so its label, notice and help are shown as text, never as
 * markup. Secrets are never read back: a saved one shows "Saved" with Replace, and a blank one
 * keeps it. A read-only field (a value a fetch stores, such as SFTP's host key) shows its value
 * with Forget, which clears it when the source is saved.
 *
 * Values while the form is edited: `{ fields, secrets, cleared }`. `fields` holds each non-secret
 * field as text (text, textarea and number fields) or true and false (a boolean); `secrets` each
 * newly typed secret; `cleared` the saved secrets removed and the read-only values forgotten.
 */

const SECRET_TYPES = [ 'secret', 'secret-textarea' ];

/**
 * @param {Object} f A form field.
 * @return {boolean} Whether it is a secret.
 */
export const isSecret = ( f ) => SECRET_TYPES.includes( f.type );

/**
 * A config's `credentials`: each secret's name to a saved credential's name.
 *
 * @param {Object|undefined} config The config.
 * @return {Object} The map.
 */
function credentialMap( config ) {
	const map = config?.credentials;
	if ( null === map || 'object' !== typeof map || Array.isArray( map ) ) {
		return {};
	}
	return Object.fromEntries(
		Object.entries( map ).filter( ( e ) => 'string' === typeof e[ 1 ] )
	);
}

/**
 * The form's first values: each field's default, or for an edit the saved config's value where
 * it has one.
 *
 * @param {Object}           form   The provider's form.
 * @param {Object|undefined} stored The saved config, for an edit.
 * @return {Object} The values.
 */
export function initialValues( form, stored ) {
	const fields = {};
	for ( const f of form.fields ) {
		if ( isSecret( f ) ) {
			continue;
		}
		const value =
			undefined === stored?.[ f.name ] ? f.default : stored[ f.name ];
		if ( 'boolean' === f.type ) {
			fields[ f.name ] = true === value;
		} else {
			fields[ f.name ] =
				'string' === typeof value || 'number' === typeof value
					? String( value )
					: '';
		}
	}
	return { fields, secrets: {}, cleared: [] };
}

/**
 * A number field's text as a number: undefined when blank, NaN when it isn't a whole number in
 * decimal digits (`Number` would also take "22.5", "1e3" and "0x16").
 *
 * @param {string} text The text typed.
 * @return {number|undefined} The number.
 */
export function numberOf( text ) {
	const trimmed = String( text ).trim();
	if ( '' === trimmed ) {
		return undefined;
	}
	return /^-?\d+$/.test( trimmed ) ? Number( trimmed ) : Number.NaN;
}

/**
 * The config the form describes, without `credentials`. An edit starts from the saved config and
 * writes only the fields changed since it opened, so keys the form doesn't show stay as they are.
 * A blank text or number field is left out. A forgotten read-only value is dropped, and so is
 * every read-only value when `host` or `port` changes: what a fetch stored belongs to the server
 * it came from.
 *
 * @param {Object}           form   The form.
 * @param {Object}           values The values.
 * @param {Object|undefined} stored The saved config.
 * @return {Object} The config.
 */
function configOf( form, values, stored ) {
	const { credentials, ...config } = stored ?? {}; // eslint-disable-line no-unused-vars
	const initial =
		undefined === stored ? undefined : initialValues( form, stored );
	for ( const f of form.fields ) {
		if ( isSecret( f ) ) {
			continue;
		}
		if ( f.readOnly ) {
			if ( values.cleared.includes( f.name ) ) {
				delete config[ f.name ];
			}
			continue;
		}
		const value = values.fields[ f.name ] ?? '';
		if ( undefined !== initial && value === initial.fields[ f.name ] ) {
			continue;
		}
		if ( 'boolean' === typeof value ) {
			config[ f.name ] = value;
			continue;
		}
		const text = 'text' === f.type ? value.trim() : value;
		let typed;
		if ( 'number' === f.type ) {
			typed = numberOf( text );
		} else {
			typed = '' === text ? undefined : text;
		}
		if ( undefined === typed ) {
			delete config[ f.name ];
		} else {
			config[ f.name ] = typed;
		}
	}
	if (
		undefined !== stored &&
		( config.host !== stored.host || config.port !== stored.port )
	) {
		for ( const f of form.fields ) {
			if ( f.readOnly ) {
				delete config[ f.name ];
			}
		}
	}
	return config;
}

/**
 * A source name as the start of a credential name: lowercase a-z, 0-9 and single hyphens.
 *
 * @param {string} text The text.
 * @return {string} The slug.
 */
function slug( text ) {
	return String( text )
		.normalize( 'NFKD' )
		.replace( /[̀-ͯ]/g, '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '-' )
		.replace( /^-+|-+$/g, '' );
}

const cut = ( text, max ) => text.slice( 0, max ).replace( /-+$/, '' );

/**
 * The credential name for a source's secret (EmDash `credentialNameFor`): the source name as a
 * slug cut to 40 characters, `-`, the secret's name, then `-2`, `-3`… until the name is free. It
 * always matches the credential names the server takes (1-64 of a-z, 0-9 and -).
 *
 * @param {string}      sourceName The source's name.
 * @param {string}      secret     The secret's name (`password`).
 * @param {Set<string>} taken      The names in use.
 * @return {string} The name.
 */
export function credentialNameFor( sourceName, secret, taken ) {
	const base = cut(
		`${ cut( slug( sourceName ), 40 ) || 'source' }-${
			slug( secret ) || 'secret'
		}`,
		64
	);
	let name = base;
	for ( let n = 2; taken.has( name ); n++ ) {
		const suffix = `-${ n }`;
		name = `${ cut( base, 64 - suffix.length ) }${ suffix }`;
	}
	return name;
}

/**
 * What a save sends (EmDash `providerSave`): the config with `credentials`, and the secrets to
 * save first. A typed secret replaces its saved credential in place when that is a secret no
 * other source names, and gets a new name otherwise. A blank one keeps its saved name unless
 * removed.
 *
 * @param {Object}   form             The form.
 * @param {Object}   values           The values.
 * @param {Object}   opts
 * @param {string}   opts.sourceName  The source's name.
 * @param {Object}   [opts.source]    The source, for an edit.
 * @param {Object[]} opts.credentials The saved credentials.
 * @param {Object[]} opts.sources     The saved sources.
 * @return {{config: Object, writes: Object[]}} The config and the secrets to save.
 */
export function providerSave( form, values, opts ) {
	const stored = opts.source?.config;
	const storedNames = credentialMap( stored );
	const taken = new Set( opts.credentials.map( ( c ) => c.name ) );
	const credentials = {};
	const writes = [];
	for ( const f of form.fields ) {
		if ( ! isSecret( f ) ) {
			continue;
		}
		const current = storedNames[ f.name ];
		const removed = values.cleared.includes( f.name );
		const value = removed ? '' : values.secrets[ f.name ] ?? '';
		if ( '' === value ) {
			if ( undefined !== current && ! removed ) {
				credentials[ f.name ] = current;
			}
			continue;
		}
		const own =
			undefined !== current &&
			opts.credentials.some(
				( c ) => c.name === current && 'secret' === c.kind
			) &&
			! opts.sources.some(
				( s ) =>
					s.id !== opts.source?.id &&
					credentialsOf( s ).includes( current )
			);
		const name = own
			? current
			: credentialNameFor( opts.sourceName, f.name, taken );
		taken.add( name );
		credentials[ f.name ] = name;
		writes.push( { name, value, created: ! own } );
	}
	const config = configOf( form, values, stored );
	if ( Object.keys( credentials ).length > 0 ) {
		config.credentials = credentials;
	}
	return { config, writes };
}

/**
 * Whether the form can be saved: required fields filled, numbers whole, required secrets set.
 *
 * @param {Object}           form   The form.
 * @param {Object}           values The values.
 * @param {Object|undefined} stored The saved config, for an edit.
 * @return {boolean} Whether it is ready.
 */
export function providerReady( form, values, stored ) {
	const storedNames = credentialMap( stored );
	return form.fields.every( ( f ) => {
		if ( f.readOnly ) {
			return true;
		}
		if ( isSecret( f ) ) {
			const kept =
				undefined !== storedNames[ f.name ] &&
				! values.cleared.includes( f.name );
			return (
				! f.required ||
				kept ||
				'' !== ( values.secrets[ f.name ] ?? '' )
			);
		}
		const value = values.fields[ f.name ] ?? '';
		if ( 'boolean' === typeof value ) {
			return true;
		}
		if ( 'number' === f.type ) {
			const n = numberOf( value );
			return undefined === n ? ! f.required : Number.isFinite( n );
		}
		return ! f.required || '' !== value.trim();
	} );
}

/**
 * The field a server message is about: the first whose name it quotes (`The FTP "port" must be
 * from 1 to 65535`), so the message shows next to it. Null when it names none.
 *
 * @param {Object} form    The form.
 * @param {string} message The server's message.
 * @return {?string} The field's name.
 */
export function fieldOfMessage( form, message ) {
	const text = String( message ?? '' );
	return (
		form.fields.find( ( f ) => text.includes( `"${ f.name }"` ) )?.name ??
		null
	);
}

/**
 * A field's label, with "(required)" for one the save needs.
 *
 * @param {Object} f The field.
 * @return {string} The label.
 */
const labelOf = ( f ) =>
	f.required && ! f.readOnly
		? sprintf(
				/* translators: %s: a field's label. */
				__( '%s (required)', 'flux-importer' ),
				f.label
		  )
		: f.label;

/**
 * The form's notice and fields.
 *
 * @param {Object}   props
 * @param {Object}   props.form     The provider's form.
 * @param {Object}   props.values   The values.
 * @param {Object}   [props.stored] The saved config, for an edit.
 * @param {Object}   [props.errors] A server message by field name.
 * @param {Function} props.onChange Called with the new values.
 * @return {JSX.Element} The fields.
 */
export function ProviderFields( {
	form,
	values,
	stored,
	errors = {},
	onChange,
} ) {
	const storedNames = credentialMap( stored );
	const [ replacing, setReplacing ] = useState( [] );
	const setField = ( name, value ) =>
		onChange( {
			...values,
			fields: { ...values.fields, [ name ]: value },
		} );
	const setSecret = ( name, value ) =>
		onChange( {
			...values,
			secrets: { ...values.secrets, [ name ]: value },
		} );
	const toggleCleared = ( name ) =>
		onChange( {
			...values,
			secrets: { ...values.secrets, [ name ]: '' },
			cleared: values.cleared.includes( name )
				? values.cleared.filter( ( n ) => n !== name )
				: [ ...values.cleared, name ],
		} );
	const withError = ( f, help ) => errors[ f.name ] ?? help;
	const errorClass = ( f ) =>
		errors[ f.name ]
			? 'flux-imports-field has-error'
			: 'flux-imports-field';

	const readOnlyField = ( f ) => {
		const cleared = values.cleared.includes( f.name );
		const value = values.fields[ f.name ];
		const shown = 'string' === typeof value ? value : '';
		let state = <code className="flux-imports-field__pin">{ shown }</code>;
		if ( cleared ) {
			state = (
				<span className="description">
					{ __( 'Cleared when you save.', 'flux-importer' ) }
				</span>
			);
		} else if ( '' === shown ) {
			state = (
				<span className="description">
					{ __( 'None yet.', 'flux-importer' ) }
				</span>
			);
		}
		return (
			<div key={ f.name } className={ errorClass( f ) }>
				<p className="flux-imports-field__label">{ f.label }</p>
				<p className="flux-imports-field__row">
					{ state }
					{ '' === shown ? null : (
						<Button
							variant="secondary"
							size="small"
							aria-label={
								cleared
									? sprintf(
											/* translators: %s: a field's label. */
											__( 'Keep %s', 'flux-importer' ),
											f.label
									  )
									: sprintf(
											/* translators: %s: a field's label. */
											__( 'Forget %s', 'flux-importer' ),
											f.label
									  )
							}
							onClick={ () => toggleCleared( f.name ) }
						>
							{ cleared
								? __( 'Keep', 'flux-importer' )
								: __( 'Forget', 'flux-importer' ) }
						</Button>
					) }
				</p>
				{ withError( f, f.help ) ? (
					<p className="description flux-imports-field__help">
						{ withError( f, f.help ) }
					</p>
				) : null }
			</div>
		);
	};

	const secretField = ( f ) => {
		const saved = undefined !== storedNames[ f.name ];
		const cleared = values.cleared.includes( f.name );
		const open = ! saved || replacing.includes( f.name );
		const input =
			'secret-textarea' === f.type ? (
				<TextareaControl
					__nextHasNoMarginBottom
					label={ labelOf( f ) }
					help={ withError( f, f.help ) }
					rows={ 4 }
					className="flux-imports-field__mono"
					spellCheck={ false }
					autoComplete="off"
					value={ values.secrets[ f.name ] ?? '' }
					onChange={ ( v ) => setSecret( f.name, v ) }
				/>
			) : (
				<TextControl
					__nextHasNoMarginBottom
					label={ labelOf( f ) }
					help={ withError( f, f.help ) }
					type="password"
					autoComplete="new-password"
					spellCheck={ false }
					value={ values.secrets[ f.name ] ?? '' }
					onChange={ ( v ) => setSecret( f.name, v ) }
				/>
			);
		if ( open ) {
			return (
				<div key={ f.name } className={ errorClass( f ) }>
					{ input }
					{ saved ? (
						<p className="flux-imports-field__row">
							<Button
								variant="secondary"
								size="small"
								aria-label={ sprintf(
									/* translators: %s: a field's label. */
									__( 'Keep the saved %s', 'flux-importer' ),
									f.label
								) }
								onClick={ () => {
									setReplacing(
										replacing.filter(
											( n ) => n !== f.name
										)
									);
									setSecret( f.name, '' );
								} }
							>
								{ __( 'Keep the saved one', 'flux-importer' ) }
							</Button>
						</p>
					) : null }
				</div>
			);
		}
		return (
			<div key={ f.name } className={ errorClass( f ) }>
				<p className="flux-imports-field__label">{ labelOf( f ) }</p>
				<p className="flux-imports-field__row">
					<span className="description">
						{ cleared
							? __( 'Removed when you save.', 'flux-importer' )
							: __( 'Saved', 'flux-importer' ) }
					</span>
					{ cleared ? null : (
						<Button
							variant="secondary"
							size="small"
							aria-label={ sprintf(
								/* translators: %s: a field's label. */
								__( 'Replace the saved %s', 'flux-importer' ),
								f.label
							) }
							onClick={ () =>
								setReplacing( [ ...replacing, f.name ] )
							}
						>
							{ __( 'Replace', 'flux-importer' ) }
						</Button>
					) }
					{ f.required ? null : (
						<Button
							variant="tertiary"
							size="small"
							aria-label={
								cleared
									? sprintf(
											/* translators: %s: a field's label. */
											__(
												'Keep the saved %s',
												'flux-importer'
											),
											f.label
									  )
									: sprintf(
											/* translators: %s: a field's label. */
											__(
												'Remove the saved %s',
												'flux-importer'
											),
											f.label
									  )
							}
							onClick={ () => toggleCleared( f.name ) }
						>
							{ cleared
								? __( 'Keep', 'flux-importer' )
								: __( 'Remove', 'flux-importer' ) }
						</Button>
					) }
				</p>
				{ withError( f, f.help ) ? (
					<p className="description flux-imports-field__help">
						{ withError( f, f.help ) }
					</p>
				) : null }
			</div>
		);
	};

	const field = ( f ) => {
		if ( f.readOnly ) {
			return readOnlyField( f );
		}
		if ( isSecret( f ) ) {
			return secretField( f );
		}
		const value = values.fields[ f.name ];
		if ( 'boolean' === f.type ) {
			return (
				<div key={ f.name } className={ errorClass( f ) }>
					<CheckboxControl
						__nextHasNoMarginBottom
						label={ f.label }
						help={ withError( f, f.help ) }
						checked={ true === value }
						onChange={ ( checked ) => setField( f.name, checked ) }
					/>
				</div>
			);
		}
		const text = 'string' === typeof value ? value : '';
		if ( 'textarea' === f.type ) {
			return (
				<div key={ f.name } className={ errorClass( f ) }>
					<TextareaControl
						__nextHasNoMarginBottom
						label={ labelOf( f ) }
						help={ withError( f, f.help ) }
						rows={ 4 }
						className="flux-imports-field__mono"
						spellCheck={ false }
						value={ text }
						onChange={ ( v ) => setField( f.name, v ) }
					/>
				</div>
			);
		}
		const notWhole =
			'number' === f.type && Number.isNaN( numberOf( text ) ?? 0 );
		const help = notWhole
			? __( 'Enter a whole number.', 'flux-importer' )
			: withError( f, f.help );
		return (
			<div
				key={ f.name }
				className={
					notWhole ? 'flux-imports-field has-error' : errorClass( f )
				}
			>
				<TextControl
					__nextHasNoMarginBottom
					label={ labelOf( f ) }
					help={ help }
					autoComplete="off"
					spellCheck={ false }
					aria-invalid={
						notWhole || errors[ f.name ] ? true : undefined
					}
					{ ...( 'number' === f.type
						? { type: 'number', inputMode: 'numeric', step: 1 }
						: {} ) }
					value={ text }
					onChange={ ( v ) => setField( f.name, v ) }
				/>
			</div>
		);
	};

	return (
		<>
			{ form.notice ? (
				<div className="notice notice-warning inline flux-imports-notice">
					<p>{ form.notice }</p>
				</div>
			) : null }
			{ form.fields.map( field ) }
		</>
	);
}
