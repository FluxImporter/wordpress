import {
	Button,
	CheckboxControl,
	SelectControl,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
import { useEffect, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	DRAFT_MODE,
	DRAFT_MODE_HELP,
	DRAFT_MODES,
	guardKeyOf,
} from '../../publishWarning.js';
import { formatNumber } from '../../ui/format.js';
import { pick, uploadProviderFile } from './api.js';
import { credentialsOf } from './display.js';
import { isOAuth, profileOf } from './oauth.js';

/**
 * A provider's form in the source dialog (EmDash `admin/home/sources/ProviderFields.tsx`): the
 * form comes from `sources/kinds`, so its label, notice and help are shown as text, never as
 * markup. Secrets are never read back: a saved one shows "Saved" with Replace, and a blank one
 * keeps it. A read-only field (a value a fetch stores, such as SFTP's host key) shows its value
 * with Forget, which clears it when the source is saved.
 *
 * A choice field (`connectors.md` §2.8) is a select whose items its picker route answers, asked
 * once each `after` entry has a value: a field, or any one of a list of fields (a typed or saved
 * secret counts), or a fixed list (`options`). With `allowOther` it also takes a value typed in
 * place of the list's.
 *
 * A credential field (`connectors.md` §10.2) is a select of the saved credentials of the kinds it
 * takes (`kinds`) and, for an OAuth credential, its `profile`. The config names the chosen one in
 * `credentials`, as a saved secret's.
 *
 * A file field (`connectors.md` §2.8, Wave 5 train 5B) uploads the file chosen at once
 * (`sources/files`), checking its extension against `accept` and its size against the site's
 * limit (`maxBytes`) first; its value is the upload the server staged,
 * `{ uploadId, name, bytes, sha256 }`, which the config holds under the field's name.
 *
 * Values while the form is edited: `{ fields, secrets, cleared }`. `fields` holds each non-secret
 * field as text (text, textarea, number and choice fields), true and false (a boolean), or an
 * upload or null (a file field);
 * `secrets` each newly typed secret; `cleared` the saved secrets removed and the read-only values
 * forgotten.
 */

const SECRET_TYPES = [ 'secret', 'secret-textarea' ];

/**
 * @param {Object} f A form field.
 * @return {boolean} Whether it is a secret.
 */
export const isSecret = ( f ) => SECRET_TYPES.includes( f.type );

/**
 * @param {Object} f A form field.
 * @return {boolean} Whether it names a saved credential.
 */
const isCredential = ( f ) => 'credential' === f.type;

/**
 * @param {Object} f A form field.
 * @return {boolean} Whether it takes an uploaded file.
 */
const isFile = ( f ) => 'file' === f.type;

/**
 * An upload as a file field's value, or null for anything else.
 *
 * @param {*} value A value.
 * @return {?Object} `{ uploadId, name, bytes, sha256 }`.
 */
const uploadOf = ( value ) =>
	null !== value &&
	'object' === typeof value &&
	'string' === typeof value.uploadId &&
	'string' === typeof value.name &&
	Number.isInteger( value.bytes ) &&
	'string' === typeof value.sha256
		? value
		: null;

/**
 * A size in words: bytes, KB or MB.
 *
 * @param {number} bytes The size.
 * @return {string} The words.
 */
function sizeOf( bytes ) {
	if ( bytes >= 1048576 ) {
		return sprintf(
			/* translators: %s: a number of megabytes. */
			__( '%s MB', 'flux-importer' ),
			formatNumber( Math.round( ( bytes / 1048576 ) * 10 ) / 10 )
		);
	}
	if ( bytes >= 1024 ) {
		return sprintf(
			/* translators: %s: a number of kilobytes. */
			__( '%s KB', 'flux-importer' ),
			formatNumber( Math.round( ( bytes / 1024 ) * 10 ) / 10 )
		);
	}
	return sprintf(
		/* translators: %s: a number of bytes. */
		_n( '%s byte', '%s bytes', bytes, 'flux-importer' ),
		formatNumber( bytes )
	);
}

/**
 * The saved credentials a credential field can name: of a kind it takes and, when it asks for a
 * profile, OAuth credentials of that profile only (a header or a secret has none, and
 * `ProviderForm::checkCredentials()` refuses it).
 *
 * @param {Object}   f           The field.
 * @param {Object[]} credentials The saved credentials.
 * @return {Object[]} Those it can name.
 */
export const credentialsFor = ( f, credentials ) =>
	credentials.filter(
		( c ) =>
			( f.kinds ?? [] ).includes( c.kind ) &&
			( ! f.profile || ( isOAuth( c ) && profileOf( c ) === f.profile ) )
	);

/**
 * @param {Object} f A form field.
 * @return {boolean} Whether its value is a whole number: a number field, or a choice whose
 *                   `valueType` is `number`.
 */
const isNumber = ( f ) =>
	'number' === f.type ||
	( 'choice' === f.type && 'number' === f.choices?.valueType );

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
 * Whether a saved value is a list of strings, which a text field shows as its items joined with
 * ", " (WordPress Pro's `statuses` and `meta`; connectors.md §2.8).
 *
 * @param {*} value The saved value.
 * @return {boolean} Whether it is one.
 */
const isTextList = ( value ) =>
	Array.isArray( value ) &&
	value.every( ( item ) => 'string' === typeof item );

/**
 * A shown list's text as a list: the pieces between commas, trimmed, without empty ones.
 *
 * @param {string} text The text.
 * @return {string[]} The list.
 */
const listOf = ( text ) =>
	String( text )
		.split( ',' )
		.map( ( piece ) => piece.trim() )
		.filter( ( piece ) => '' !== piece );

/**
 * The form's first values: each field's default, or for an edit the saved config's value where
 * it has one. A text field's saved list of strings shows as its items joined with ", ".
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
		if ( isCredential( f ) ) {
			fields[ f.name ] = credentialMap( stored )[ f.name ] ?? '';
			continue;
		}
		if ( isFile( f ) ) {
			fields[ f.name ] = uploadOf( stored?.[ f.name ] );
			continue;
		}
		const value =
			undefined === stored?.[ f.name ] ? f.default : stored[ f.name ];
		if ( 'boolean' === f.type ) {
			fields[ f.name ] = true === value;
		} else if ( 'text' === f.type && isTextList( value ) ) {
			fields[ f.name ] = value.join( ', ' );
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
 * A blank text or number field is left out. A text field that shows a saved list of strings saves
 * a list when it changes, the pieces between commas, and removes the key when it is blank, so the
 * provider's default applies; an untouched empty list stays as saved (connectors.md §2.8). A
 * forgotten read-only value is dropped, and so is every read-only value when `host` or `port`
 * changes: what a fetch stored belongs to the server it came from.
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
		if ( isSecret( f ) || isCredential( f ) ) {
			continue;
		}
		if ( f.readOnly ) {
			if ( values.cleared.includes( f.name ) ) {
				delete config[ f.name ];
			}
			continue;
		}
		if ( isFile( f ) ) {
			const upload = uploadOf( values.fields[ f.name ] );
			if (
				undefined !== initial &&
				JSON.stringify( upload ) ===
					JSON.stringify( initial.fields[ f.name ] )
			) {
				continue;
			}
			if ( null === upload ) {
				delete config[ f.name ];
			} else {
				config[ f.name ] = upload;
			}
			continue;
		}
		const value = values.fields[ f.name ] ?? '';
		const unchanged =
			undefined !== initial && value === initial.fields[ f.name ];
		const storedValue = stored?.[ f.name ];
		const storedList = 'text' === f.type && isTextList( storedValue );
		// A blank field that showed a saved list removes it, so the provider's default applies
		// (ruling 12-24). An untouched empty list stays as saved: Pro's parsers always save
		// `meta: []`, which must not look edited (dialog-lists review I1).
		if (
			storedList &&
			'string' === typeof value &&
			0 === listOf( value ).length
		) {
			if ( ! unchanged || 0 !== storedValue.length ) {
				delete config[ f.name ];
			}
			continue;
		}
		if ( unchanged ) {
			continue;
		}
		if ( 'boolean' === typeof value ) {
			config[ f.name ] = value;
			continue;
		}
		if ( storedList ) {
			config[ f.name ] = listOf( value );
			continue;
		}
		const text =
			'text' === f.type || 'choice' === f.type ? value.trim() : value;
		let typed;
		if ( isNumber( f ) ) {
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
		if ( isCredential( f ) ) {
			const chosen = String( values.fields[ f.name ] ?? '' );
			if ( '' !== chosen ) {
				credentials[ f.name ] = chosen;
			}
			continue;
		}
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
		if ( isFile( f ) ) {
			return ! f.required || null !== uploadOf( values.fields[ f.name ] );
		}
		const value = values.fields[ f.name ] ?? '';
		if ( 'boolean' === typeof value ) {
			return true;
		}
		if ( isCredential( f ) ) {
			return ! f.required || '' !== value;
		}
		if ( isNumber( f ) ) {
			const n = numberOf( value );
			return undefined === n ? ! f.required : Number.isFinite( n );
		}
		// A field that shows a saved list is blank when nothing is left once split (" , ").
		if ( 'text' === f.type && isTextList( stored?.[ f.name ] ) ) {
			return ! f.required || 0 < listOf( value ).length;
		}
		return ! f.required || '' !== value.trim();
	} );
}

/**
 * Whether a field has a value for a choice field's `after`: text typed, a number, a boolean, or a
 * secret typed or saved and not removed.
 *
 * @param {Object}           form   The form.
 * @param {string}           name   The field's name.
 * @param {Object}           values The values.
 * @param {Object|undefined} stored The saved config.
 * @return {boolean} Whether it has one.
 */
function hasValue( form, name, values, stored ) {
	const f = form.fields.find( ( field ) => field.name === name );
	if ( ! f ) {
		return false;
	}
	if ( isSecret( f ) ) {
		return (
			'' !== ( values.secrets[ name ] ?? '' ) ||
			( undefined !== credentialMap( stored )[ name ] &&
				! values.cleared.includes( name ) )
		);
	}
	const value = values.fields[ name ];
	if ( isFile( f ) ) {
		return null !== uploadOf( value );
	}
	return 'boolean' === typeof value || '' !== String( value ?? '' ).trim();
}

/**
 * A field's value as its config holds it: a whole number for a number field or a `number` choice,
 * true or false for a boolean, the upload for a file field, trimmed text otherwise.
 *
 * @param {Object}         f     The field.
 * @param {string|boolean} value Its value in the form.
 * @return {*} The value.
 */
function typedValue( f, value ) {
	if ( 'boolean' === typeof value ) {
		return value;
	}
	if ( isFile( f ) ) {
		return uploadOf( value );
	}
	if ( isNumber( f ) ) {
		return numberOf( value );
	}
	return 'textarea' === f.type ? value : String( value ).trim();
}

/**
 * A choice field's picker request (`connectors.md` §2.8, as EmDash's `pickerRequest`): the
 * non-secret fields before it and those it waits for, wherever the form lists them, that have a
 * value; each secret typed (`secrets`), which wins over the saved one, and each saved one
 * otherwise kept (`credentials`, by credential name). Later choices and saved keys the form
 * doesn't show are left out, so choosing one doesn't ask again.
 *
 * @param {Object}           form   The form.
 * @param {Object}           field  The choice field.
 * @param {Object}           values The values.
 * @param {Object|undefined} stored The saved config.
 * @return {{config: Object, credentials?: Object, secrets: Object}} The request.
 */
export function pickerRequest( form, field, values, stored ) {
	const after = new Set( ( field.choices?.after ?? [] ).flat() );
	const storedNames = credentialMap( stored );
	const config = {};
	const credentials = {};
	const secrets = {};
	let before = true;
	for ( const f of form.fields ) {
		if ( f === field ) {
			before = false;
			continue;
		}
		if ( isCredential( f ) ) {
			const chosen = String( values.fields[ f.name ] ?? '' );
			if ( '' !== chosen ) {
				credentials[ f.name ] = chosen;
			}
			continue;
		}
		if ( isSecret( f ) ) {
			if ( values.cleared.includes( f.name ) ) {
				continue;
			}
			const typed = values.secrets[ f.name ] ?? '';
			if ( '' !== typed ) {
				secrets[ f.name ] = typed;
			} else if ( undefined !== storedNames[ f.name ] ) {
				credentials[ f.name ] = storedNames[ f.name ];
			}
			continue;
		}
		if (
			( before || after.has( f.name ) ) &&
			! values.cleared.includes( f.name ) &&
			hasValue( form, f.name, values, stored )
		) {
			config[ f.name ] = typedValue( f, values.fields[ f.name ] );
		}
	}
	return {
		config,
		...( Object.keys( credentials ).length > 0 ? { credentials } : {} ),
		secrets,
	};
}

/**
 * Labels joined as `connectors.md` §2.8 joins them: with ", ", and with " or " (`any`) or " and "
 * before the last. "A", "A or B", "A, B and C".
 *
 * @param {string[]} labels The labels.
 * @param {boolean}  any    Whether any one of them will do.
 * @return {string} The labels.
 */
function joined( labels, any ) {
	if ( labels.length < 2 ) {
		return labels[ 0 ] ?? '';
	}
	const list = labels.slice( 0, -1 ).join( ', ' );
	const last = labels[ labels.length - 1 ];
	return any
		? sprintf(
				/* translators: 1: field labels, comma-separated; 2: the last label. Any one will do. */
				__( '%1$s or %2$s', 'flux-importer' ),
				list,
				last
		  )
		: sprintf(
				/* translators: 1: field labels, comma-separated; 2: the last label. */
				__( '%1$s and %2$s', 'flux-importer' ),
				list,
				last
		  );
}

/** How long typing pauses before a picker route is asked, in milliseconds. */
const PICK_DELAY = 300;

/** The select's value for "Other…" (`allowOther`): no item's value, which is text a form gives. */
const OTHER = '\u0000other';

/**
 * A choice field: a select of the items its route answers, asked once its `after` fields have
 * values (it names the ones it waits for) and again once its request stops changing for
 * `PICK_DELAY`, or of its fixed `options`, which no route is asked for. A request superseded is
 * aborted. A saved value the route no longer lists stays, marked "(not found)"; an item whose
 * value is "" (Airtable's "All records") stands for an empty value, in place of the placeholder.
 * The route's error shows under the select with Try again.
 *
 * With `allowOther` (Wave 3: S3's bucket, which many keys can't list, and Notion's data source,
 * whose ID can be pasted) the select ends with "Other…", which opens a text box for a value the
 * list lacks. A saved value the list lacks shows in that box as typed, never as "(not found)".
 *
 * @param {Object}   props
 * @param {Object}   props.form     The form.
 * @param {Object}   props.field    The choice field.
 * @param {Object}   props.values   The values.
 * @param {Object}   [props.stored] The saved config.
 * @param {string}   [props.error]  A server message about the field.
 * @param {string}   props.label    The field's label.
 * @param {Function} props.onChoose Called with the value chosen, as text.
 * @return {JSX.Element} The field.
 */
function ChoiceField( {
	form,
	field: f,
	values,
	stored,
	error,
	label,
	onChoose,
} ) {
	// An `after` entry is a name or a list of names, any one of which will do.
	const waitingFor = ( f.choices?.after ?? [] )
		.map( ( entry ) => ( Array.isArray( entry ) ? entry : [ entry ] ) )
		.filter(
			( names ) =>
				! names.some( ( name ) =>
					hasValue( form, name, values, stored )
				)
		);
	const ready = 0 === waitingFor.length;
	// Try again bumps `attempt`, which is part of the key, so the same request is asked again.
	const [ attempt, setAttempt ] = useState( 0 );
	const key = ready
		? `${ attempt }\n${ JSON.stringify(
				pickerRequest( form, f, values, stored )
		  ) }`
		: '';
	const [ fetched, setAnswer ] = useState( { status: 'idle' } );
	const [ otherChosen, setOtherChosen ] = useState( false );
	const fixed = Array.isArray( f.choices?.options )
		? f.choices.options
		: null;
	const route = null === fixed ? f.choices?.route : undefined;
	const allowOther = true === f.choices?.allowOther;
	// A fixed list is never asked for: it is there at once.
	const answer = null === fixed ? fetched : { status: 'ready', items: fixed };

	useEffect( () => {
		if ( '' === key || undefined === route ) {
			setAnswer( { status: 'idle' } );
			return undefined;
		}
		const controller = new window.AbortController();
		const body = JSON.parse( key.slice( key.indexOf( '\n' ) + 1 ) );
		setAnswer( { status: 'loading' } );
		const timer = setTimeout( () => {
			pick( route, body, controller.signal )
				.then( ( got ) => {
					if ( ! controller.signal.aborted ) {
						setAnswer( {
							status: 'ready',
							items: got.items,
							notice: got.notice,
						} );
					}
				} )
				.catch( ( e ) => {
					if ( ! controller.signal.aborted ) {
						setAnswer( {
							status: 'error',
							message:
								e?.message ||
								__(
									'The choices could not be loaded.',
									'flux-importer'
								),
						} );
					}
				} );
		}, PICK_DELAY );
		return () => {
			controller.abort();
			clearTimeout( timer );
		};
	}, [ key, route ] );

	const value = String( values.fields[ f.name ] ?? '' );
	const items = answer.items ?? [];
	// Each value once, the first wins (as EmDash's `readAnswer`).
	const options = [];
	for ( const item of items ) {
		const v = String( item.value );
		// "Other…" owns its value: an item with it would open the text box.
		if ( OTHER !== v && ! options.some( ( o ) => o.value === v ) ) {
			options.push( { value: v, label: item.label } );
		}
	}
	// An item for "" takes the placeholder's place, so choosing it shows as chosen.
	if ( ! options.some( ( o ) => '' === o.value ) ) {
		options.unshift( {
			value: '',
			label:
				'loading' === answer.status
					? __( 'Loading…', 'flux-importer' )
					: __( 'Choose…', 'flux-importer' ),
		} );
	}
	const listed = options.some( ( o ) => o.value === value );
	// Typed in the box: "Other…" chosen, or a value the list lacks once it isn't loading.
	const other =
		allowOther &&
		( otherChosen ||
			( '' !== value && ! listed && 'loading' !== answer.status ) );
	if ( '' !== value && ! listed && ! other ) {
		options.push( {
			value,
			label:
				'ready' === answer.status
					? sprintf(
							/* translators: %s: a saved value the list no longer has. */
							__( '%s (not found)', 'flux-importer' ),
							value
					  )
					: value,
		} );
	}
	if ( allowOther ) {
		options.push( {
			value: OTHER,
			label: __( 'Other…', 'flux-importer' ),
		} );
	}
	const problem = 'error' === answer.status ? answer.message : error;
	// What the select is described by (as EmDash's description): the fields it waits for, else the
	// answer's notice or that it lists nothing, then the field's help. A route's error wins.
	let lines;
	if ( ! ready ) {
		lines = [
			sprintf(
				/* translators: %s: the labels of the fields a list of choices waits for. */
				__( 'Fill in %s first.', 'flux-importer' ),
				joined(
					waitingFor.map( ( names ) =>
						joined(
							names.map(
								( name ) =>
									form.fields.find( ( x ) => x.name === name )
										?.label ?? name
							),
							true
						)
					),
					false
				)
			),
		];
	} else {
		const empty =
			'ready' === answer.status &&
			0 === items.length &&
			undefined === answer.notice &&
			! allowOther;
		lines = [
			answer.notice ??
				( empty
					? __( 'Nothing to choose from.', 'flux-importer' )
					: undefined ),
			f.help,
		].filter( ( line ) => undefined !== line && '' !== line );
	}
	let help = problem;
	if ( ! problem && lines.length > 0 ) {
		help =
			1 === lines.length ? (
				lines[ 0 ]
			) : (
				<>
					{ lines.map( ( line ) => (
						<span key={ line } className="flux-imports-field__line">
							{ line }
						</span>
					) ) }
				</>
			);
	}
	return (
		<div
			className={
				problem ? 'flux-imports-field has-error' : 'flux-imports-field'
			}
		>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ label }
				help={ help }
				value={ other ? OTHER : value }
				options={ options }
				disabled={ ! ready || 'loading' === answer.status }
				aria-invalid={ problem ? true : undefined }
				onChange={ ( v ) => {
					if ( OTHER === v ) {
						setOtherChosen( true );
						return;
					}
					setOtherChosen( false );
					onChoose( v );
				} }
			/>
			{ other ? (
				<TextControl
					__nextHasNoMarginBottom
					hideLabelFromVision
					label={ sprintf(
						/* translators: %s: a field's label. */
						__( '%s: other value', 'flux-importer' ),
						f.label
					) }
					autoComplete="off"
					spellCheck={ false }
					{ ...( isNumber( f ) ? { inputMode: 'numeric' } : {} ) }
					disabled={ ! ready }
					value={ value }
					onChange={ onChoose }
				/>
			) : null }
			{ 'error' === answer.status ? (
				<p className="flux-imports-field__row">
					<Button
						variant="secondary"
						size="small"
						aria-label={ sprintf(
							/* translators: %s: a field's label. */
							__( 'Try again for %s', 'flux-importer' ),
							f.label
						) }
						onClick={ () => setAttempt( ( n ) => n + 1 ) }
					>
						{ __( 'Try again', 'flux-importer' ) }
					</Button>
				</p>
			) : null }
		</div>
	);
}

/**
 * What a WordPress export's file field says (`connectors.md` §2.18.4, D42): WXR holds the stored
 * form of each post, and `rest` mode gives the rendered one.
 */
const WXR_NOTE = __(
	'A WordPress export holds each post as it is stored: block markup, unexpanded shortcodes, and line breaks instead of paragraphs in classic posts. For the content as visitors see it, use REST mode.',
	'flux-importer'
);

/**
 * A file field: the upload it holds, if any, and a file input that uploads the file chosen at
 * once. A name that ends in none of `accept` (whatever its case) or a file past `maxBytes` is
 * refused before it is sent; the server's refusal shows under the input, and the value stays as
 * it was until an upload succeeds.
 *
 * @param {Object}   props
 * @param {Object}   props.field    The file field.
 * @param {string}   props.kind     The provider's kind.
 * @param {*}        props.value    Its value.
 * @param {string}   [props.error]  A server message about the field.
 * @param {string}   props.label    The field's label.
 * @param {Function} props.onUpload Called with the new upload.
 * @return {JSX.Element} The field.
 */
function FileField( { field: f, kind, value, error, label, onUpload } ) {
	const [ status, setStatus ] = useState( { busy: false, problem: null } );
	const upload = uploadOf( value );
	const accept = f.accept ?? [];
	const id = `flux-file-${ kind }-${ f.name }`;
	const choose = ( file ) => {
		if ( ! file ) {
			return;
		}
		const lower = file.name.toLowerCase();
		if ( ! accept.some( ( ext ) => lower.endsWith( ext ) ) ) {
			setStatus( {
				busy: false,
				problem: sprintf(
					/* translators: %s: the extensions a file field takes, such as .xml. */
					__(
						'Choose a file whose name ends in %s.',
						'flux-importer'
					),
					accept.join( __( ' or ', 'flux-importer' ) )
				),
			} );
			return;
		}
		if ( Number.isInteger( f.maxBytes ) && file.size > f.maxBytes ) {
			setStatus( {
				busy: false,
				problem: sprintf(
					/* translators: %s: the site's upload limit, such as 64 MB. */
					__(
						'The file is larger than this site’s upload limit of %s.',
						'flux-importer'
					),
					sizeOf( f.maxBytes )
				),
			} );
			return;
		}
		setStatus( { busy: true, problem: null } );
		uploadProviderFile( kind, f.name, file )
			.then( ( got ) => {
				setStatus( { busy: false, problem: null } );
				onUpload( got );
			} )
			.catch( ( e ) =>
				setStatus( {
					busy: false,
					problem:
						e?.message ||
						__(
							'The file could not be uploaded.',
							'flux-importer'
						),
				} )
			);
	};
	const problem = status.problem ?? error;
	const lines = [
		status.busy ? __( 'Uploading…', 'flux-importer' ) : null,
		'wordpress' === kind ? WXR_NOTE : null,
		f.help,
		Number.isInteger( f.maxBytes )
			? sprintf(
					/* translators: %s: the site's upload limit, such as 64 MB. */
					__( 'Up to %s.', 'flux-importer' ),
					sizeOf( f.maxBytes )
			  )
			: null,
	].filter( ( line ) => line );
	return (
		<div
			className={
				problem ? 'flux-imports-field has-error' : 'flux-imports-field'
			}
		>
			<label className="flux-imports-field__label" htmlFor={ id }>
				{ label }
			</label>
			{ upload ? (
				<p className="flux-imports-field__row">
					<span>
						{ sprintf(
							/* translators: 1: a file's name, 2: its size. */
							__( '%1$s (%2$s)', 'flux-importer' ),
							upload.name,
							sizeOf( upload.bytes )
						) }
					</span>
				</p>
			) : null }
			<input
				id={ id }
				type="file"
				accept={ accept.join( ',' ) }
				disabled={ status.busy }
				aria-invalid={ problem ? true : undefined }
				onChange={ ( e ) => {
					choose( e.target.files?.[ 0 ] );
					e.target.value = '';
				} }
			/>
			{ problem ? (
				<p className="description flux-imports-field__help">
					{ problem }
				</p>
			) : null }
			{ lines.map( ( line ) => (
				<p
					key={ line }
					className="description flux-imports-field__help"
				>
					{ line }
				</p>
			) ) }
		</div>
	);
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
 * The form with the draft-mode help line (`connectors.md` D72) after the help of the field that
 * sets the kind's draft mode (`DRAFT_MODES`), such as Sanity's perspective, while the values are
 * in that mode (EmDash's source dialog says it only then too).
 *
 * @param {Object} form     The provider's form.
 * @param {string} kind     The provider's kind.
 * @param {Object} [fields] The values' fields (`values.fields`).
 * @return {Object} The form.
 */
export function withDraftModeHelp( form, kind, fields ) {
	const mode = Object.hasOwn( DRAFT_MODES, kind )
		? DRAFT_MODES[ kind ]
		: null;
	if (
		null === mode ||
		! Array.isArray( form?.fields ) ||
		DRAFT_MODE !== guardKeyOf( kind, fields )
	) {
		return form;
	}
	return {
		...form,
		fields: form.fields.map( ( f ) =>
			f.name === mode.key
				? {
						...f,
						help:
							'string' === typeof f.help && '' !== f.help
								? `${ f.help } ${ DRAFT_MODE_HELP }`
								: DRAFT_MODE_HELP,
				  }
				: f
		),
	};
}

/**
 * The form's notice and fields.
 *
 * @param {Object}   props
 * @param {Object}   props.form          The provider's form.
 * @param {Object}   props.values        The values.
 * @param {Object}   [props.stored]      The saved config, for an edit.
 * @param {Object}   [props.errors]      A server message by field name.
 * @param {Object[]} [props.credentials] The saved credentials, for a credential field.
 * @param {string}   [props.kind]        The provider's kind, which a file field uploads for.
 * @param {Function} props.onChange      Called with the new values.
 * @return {JSX.Element} The fields.
 */
export function ProviderFields( {
	form: given,
	kind = '',
	values,
	stored,
	errors = {},
	credentials = [],
	onChange,
} ) {
	const form = withDraftModeHelp( given, kind, values.fields );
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

	const credentialField = ( f ) => {
		const chosen = String( values.fields[ f.name ] ?? '' );
		const options = credentialsFor( f, credentials ).map( ( c ) => ( {
			value: c.name,
			label: c.name,
		} ) );
		if ( '' !== chosen && ! options.some( ( o ) => o.value === chosen ) ) {
			options.push( {
				value: chosen,
				label: sprintf(
					/* translators: %s: a credential's name. */
					__( '%s (missing)', 'flux-importer' ),
					chosen
				),
			} );
		}
		return (
			<div key={ f.name } className={ errorClass( f ) }>
				<SelectControl
					__nextHasNoMarginBottom
					label={ labelOf( f ) }
					help={ withError(
						f,
						f.help ??
							__(
								'Add one under Credentials, below the sources.',
								'flux-importer'
							)
					) }
					value={ chosen }
					options={ [
						{
							value: '',
							label: __( 'Choose a credential', 'flux-importer' ),
						},
						...options,
					] }
					onChange={ ( v ) => setField( f.name, v ) }
				/>
			</div>
		);
	};

	const field = ( f ) => {
		if ( f.readOnly ) {
			return readOnlyField( f );
		}
		if ( isCredential( f ) ) {
			return credentialField( f );
		}
		if ( isSecret( f ) ) {
			return secretField( f );
		}
		if ( isFile( f ) ) {
			return (
				<FileField
					key={ f.name }
					field={ f }
					kind={ kind }
					value={ values.fields[ f.name ] }
					error={ errors[ f.name ] }
					label={ labelOf( f ) }
					onUpload={ ( upload ) => setField( f.name, upload ) }
				/>
			);
		}
		if ( 'choice' === f.type ) {
			return (
				<ChoiceField
					key={ f.name }
					form={ form }
					field={ f }
					values={ values }
					stored={ stored }
					error={ errors[ f.name ] }
					label={ labelOf( f ) }
					onChoose={ ( v ) => setField( f.name, v ) }
				/>
			);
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
						? { inputMode: 'numeric' }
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
