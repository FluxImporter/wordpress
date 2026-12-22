import {
	Button,
	CheckboxControl,
	RadioControl,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { speak } from '@wordpress/a11y';
import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';

/**
 * The Details panel's per-type settings (EmDash `admin/wizard/map/detail/settings.tsx`), exactly as
 * the template grammar has them (`template-format.md`, `TemplateValidator::fieldMapping` and
 * `taxonomies`). A setting the user has not set stays out of the mapping: choosing the engine's
 * default, or emptying a text setting, removes the key, so a template round-trips unchanged.
 *
 * Every component takes `mapping` and `set( key, value )`, where `undefined` removes the key.
 */

/** The engine's yes and no values (`ValueConverters::TRUE_TOKENS`, `FALSE_TOKENS`). */
export const TRUE_TOKENS = [ 'true', 'yes', 'y', '1', 'on' ];
export const FALSE_TOKENS = [ 'false', 'no', 'n', '0', 'off' ];

/** `true` and `false` take at most 50 values of 1 to 100 characters (`TemplateValidator::tokens`). */
const TOKENS_MAX = 50;
const TOKEN_LENGTH_MAX = 100;

/** A `map` entry's longest source value and option (`TemplateValidator::optionMap`). */
const MAP_KEY_MAX = 200;

/** The separators' defaults (`template-format.md` §2, EmDash `DEFAULT_SEPARATOR`, `DEFAULT_HIERARCHY`). */
const DEFAULT_SEPARATOR = ',';
const DEFAULT_HIERARCHY = '/';

const str = ( v ) => ( 'string' === typeof v ? v : undefined );
const bool = ( v, fallback ) => ( 'boolean' === typeof v ? v : fallback );

/**
 * A text setting, written when the input loses focus. With `required`, an emptied input goes back
 * to the saved value instead of removing it. `check` says what the grammar would refuse: the input
 * then keeps the text, shows why, and writes nothing.
 *
 * @param {Object}   props
 * @param {string}   props.label       The label.
 * @param {?string}  props.value       The saved value.
 * @param {Function} props.onCommit    Called with the new value, or undefined when emptied.
 * @param {Function} [props.check]     The refusal of a value, or null.
 * @param {string}   [props.help]      The help line.
 * @param {number}   [props.maxLength] The longest value.
 * @param {boolean}  [props.required]  Whether it can't be emptied.
 * @param {boolean}  [props.mono]      Whether it is code (an expression).
 * @return {JSX.Element} The input.
 */
export function TextSetting( {
	label,
	value,
	onCommit,
	check,
	help,
	maxLength,
	required = false,
	mono = false,
} ) {
	const [ draft, setDraft ] = useState( value ?? '' );
	const [ refusal, setRefusal ] = useState( null );
	useEffect( () => setDraft( value ?? '' ), [ value ] );
	const classes = [
		refusal ? 'has-error' : '',
		mono ? 'flux-imports-field__mono' : '',
	]
		.filter( Boolean )
		.join( ' ' );
	return (
		<TextControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ label }
			value={ draft }
			maxLength={ maxLength }
			help={ refusal ?? help }
			spellCheck={ false }
			autoComplete="off"
			aria-invalid={ refusal ? true : undefined }
			className={ classes || undefined }
			onChange={ setDraft }
			onBlur={ () => {
				if ( '' === draft.trim() && required ) {
					setDraft( value ?? '' );
					return;
				}
				const next = '' === draft ? undefined : draft;
				const problem = check?.( next ) ?? null;
				setRefusal( problem );
				// Focus has left the field by now, so the refusal is said aloud (review Minor 2).
				if ( null !== problem ) {
					speak( problem, 'assertive' );
				}
				if ( null === problem && next !== value ) {
					onCommit( next );
				}
			} }
		/>
	);
}

/**
 * A choice setting. Choosing `fallback`, the engine's default, removes the key.
 *
 * @param {Object}   props
 * @param {string}   props.label    The label.
 * @param {string}   props.name     The mapping's key.
 * @param {Object}   props.mapping  The mapping.
 * @param {Function} props.set      Sets a key.
 * @param {string}   props.fallback The engine's default.
 * @param {Object[]} props.options  `{value, label}`.
 * @param {string}   [props.help]   The help line.
 * @return {JSX.Element} The select.
 */
function ChoiceSetting( {
	label,
	name,
	mapping,
	set,
	fallback,
	options,
	help,
} ) {
	return (
		<SelectControl
			__nextHasNoMarginBottom
			__next40pxDefaultSize
			label={ label }
			help={ help }
			value={ str( mapping[ name ] ) ?? fallback }
			options={ options }
			onChange={ ( v ) => set( name, v === fallback ? undefined : v ) }
		/>
	);
}

/**
 * A yes-or-no setting. Ticked or not, it is written only when it differs from the engine's default.
 *
 * @param {Object}   props
 * @param {string}   props.label    The label.
 * @param {string}   props.name     The mapping's key.
 * @param {Object}   props.mapping  The mapping.
 * @param {Function} props.set      Sets a key.
 * @param {boolean}  props.fallback The engine's default.
 * @param {string}   [props.help]   The help line.
 * @return {JSX.Element} The checkbox.
 */
function FlagSetting( { label, name, mapping, set, fallback, help } ) {
	return (
		<CheckboxControl
			__nextHasNoMarginBottom
			label={ label }
			help={ help }
			checked={ bool( mapping[ name ], fallback ) }
			onChange={ ( on ) => set( name, on === fallback ? undefined : on ) }
		/>
	);
}

/**
 * A separator (1 to 10 characters; `separator` and `hierarchy` in the grammar).
 *
 * @param {Object}   props
 * @param {string}   props.label   The label.
 * @param {string}   props.name    `separator` or `hierarchy`.
 * @param {Object}   props.mapping The mapping.
 * @param {Function} props.set     Sets a key.
 * @param {string}   props.help    The help line.
 * @param {Function} [props.check] The refusal of a value, or null.
 * @return {JSX.Element} The input.
 */
function SeparatorSetting( { label, name, mapping, set, help, check } ) {
	return (
		<TextSetting
			label={ label }
			value={ str( mapping[ name ] ) }
			maxLength={ 10 }
			help={ help }
			check={ check }
			onCommit={ ( v ) => set( name, v ) }
		/>
	);
}

/**
 * Decimal and thousands separators (`number`). The grammar refuses a thousands separator equal to
 * the decimal one, so such a choice is refused here and not written.
 *
 * @param {Object}   props
 * @param {Object}   props.mapping The mapping.
 * @param {Function} props.set     Sets a key.
 * @return {JSX.Element} The settings.
 */
export function NumberSettings( { mapping, set } ) {
	const [ refused, setRefused ] = useState( false );
	const chars = {
		'.': __( 'Point (.)', 'flux-importer' ),
		',': __( 'Comma (,)', 'flux-importer' ),
		' ': __( 'Space', 'flux-importer' ),
		"'": __( "Apostrophe (')", 'flux-importer' ),
		_: __( 'Underscore (_)', 'flux-importer' ),
	};
	const decimal = str( mapping.decimal ) ?? '.';
	const thousands = str( mapping.thousands ) ?? '';
	const write = ( key, value ) => {
		const next = { decimal, thousands, [ key ]: value };
		if ( '' !== next.thousands && next.thousands === next.decimal ) {
			setRefused( true );
			speak(
				__(
					'The thousands separator must differ from the decimal separator.',
					'flux-importer'
				),
				'assertive'
			);
			return;
		}
		setRefused( false );
		if ( 'decimal' === key ) {
			set( 'decimal', '.' === value ? undefined : value );
		} else {
			set( 'thousands', '' === value ? undefined : value );
		}
	};
	return (
		<>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Decimal separator', 'flux-importer' ) }
				value={ decimal }
				options={ [ '.', ',' ].map( ( c ) => ( {
					value: c,
					label: chars[ c ],
				} ) ) }
				onChange={ ( v ) => write( 'decimal', v ) }
			/>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Thousands separator', 'flux-importer' ) }
				value={ thousands }
				aria-invalid={ refused ? true : undefined }
				className={ refused ? 'has-error' : undefined }
				help={
					refused
						? __(
								'The thousands separator must differ from the decimal separator.',
								'flux-importer'
						  )
						: undefined
				}
				options={ [
					{ value: '', label: __( 'None', 'flux-importer' ) },
					...[ ',', '.', ' ', "'", '_' ].map( ( c ) => ( {
						value: c,
						label: chars[ c ],
					} ) ),
				] }
				onChange={ ( v ) => write( 'thousands', v ) }
			/>
		</>
	);
}

/**
 * How a date is read and written (`date`): its source format, timezone and, for a target that holds
 * text, the format it is written in. A post's date is a date, so it takes no output format.
 *
 * @param {Object}   props
 * @param {Object}   props.mapping The mapping.
 * @param {Function} props.set     Sets a key.
 * @param {boolean}  props.output  Whether the target holds text.
 * @return {JSX.Element} The settings.
 */
export function DateSettings( { mapping, set, output } ) {
	const tz = str( mapping.tz ) ?? 'UTC';
	const zones = [
		{ value: 'UTC', label: __( 'UTC', 'flux-importer' ) },
		{ value: 'site', label: __( 'The site’s timezone', 'flux-importer' ) },
	];
	// A saved template's other IANA zone stays a choice, so showing it loses nothing.
	if ( ! zones.some( ( z ) => z.value === tz ) ) {
		zones.push( { value: tz, label: tz } );
	}
	return (
		<>
			<TextSetting
				label={ __( 'Date format', 'flux-importer' ) }
				help={ __(
					'Luxon tokens, such as dd/MM/yyyy, or unix. Leave it empty for ISO 8601 dates.',
					'flux-importer'
				) }
				value={ str( mapping.format ) }
				onCommit={ ( v ) => set( 'format', v ) }
			/>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Timezone', 'flux-importer' ) }
				help={ __(
					'The timezone of dates the source writes without an offset.',
					'flux-importer'
				) }
				value={ tz }
				options={ zones }
				onChange={ ( v ) => set( 'tz', 'UTC' === v ? undefined : v ) }
			/>
			{ output ? (
				<TextSetting
					label={ __( 'Output format', 'flux-importer' ) }
					help={ __(
						'How the date is written into this field, such as yyyyMMdd. Empty writes the time in UTC as ISO 8601.',
						'flux-importer'
					) }
					maxLength={ 100 }
					value={ str( mapping.output ) }
					onCommit={ ( v ) => set( 'output', v ) }
				/>
			) : null }
		</>
	);
}

/** An ISO 8601 date or date-time as the engine reads it, with its offset or `Z` captured last. */
const ISO_DATE =
	/^([+-]\d{6}|\d{4})(?:-?\d\d(?:-?\d\d)?)?(?:[Tt]\d\d(?::?\d\d(?::?\d\d(?:[.,]\d+)?)?)?(Z|[+-]\d\d(?::?\d\d)?)?)?$/;

/**
 * RFC 2822 text as the `"rfc2822"` format reads it first (template-format.md §12.1): comments in
 * parentheses (they nest) become a space, whitespace runs one space, and the text is trimmed.
 *
 * @param {string} text The text.
 * @return {?string} The cleaned text, or null for an unmatched `(` or `)`.
 */
function cleanRfc2822( text ) {
	let depth = 0;
	let out = '';
	for ( const ch of text ) {
		if ( '(' === ch ) {
			out += 0 === depth ? ' ' : '';
			depth++;
		} else if ( ')' === ch ) {
			if ( 0 === depth ) {
				return null;
			}
			depth--;
		} else if ( 0 === depth ) {
			out += ch;
		}
	}
	// Only a leading or trailing space is trimmed, as `admin/limits.ts` does.
	return 0 === depth
		? out.replace( /[ \t\r\n]+/g, ' ' ).replace( /^ | $/g, '' )
		: null;
}

/**
 * Whether a value read for the Published date names no timezone (template-format.md §11.1, D17):
 * ISO 8601 text with no `Z` or offset after its time, a date-only value, or text read with a
 * format that has no unquoted `Z` or `z` token. Unix times name an instant, `"rfc2822"` text names
 * one when it ends in a zone (§12.1), and text the format can't read, or one of WordPress's zero
 * dates, says nothing.
 *
 * @param {*}       value  A sample value.
 * @param {?string} format The mapping's `format`.
 * @return {boolean} Whether it names no timezone.
 */
export function namesNoTimezone( value, format ) {
	const text = 'string' === typeof value ? value.trim() : '';
	if ( '' === text || text.startsWith( '0000-00-00' ) ) {
		return false;
	}
	if ( 'unix' === format || 'unixMs' === format ) {
		return false;
	}
	if ( 'rfc2822' === format ) {
		// §12.1 trims only space, tab, CR and LF, so the value is read as it is.
		const cleaned = cleanRfc2822( value );
		return (
			null !== cleaned &&
			! / (?:[+-]\d{4}|ut|gmt|z|[ecmp][sd]t)$/i.test( cleaned )
		);
	}
	if ( format ) {
		// Quoted text is literal; every other Z or z is a timezone token.
		return ! /[Zz]/.test( format.replace( /'[^']*'?/g, '' ) );
	}
	const match = ISO_DATE.exec( text );
	return null !== match && undefined === match[ 2 ];
}

/**
 * The Published date's settings (template-format.md §11): the `date` mapping's format and
 * timezone, without an output format. An unset timezone reads dates as UTC and is kept apart from
 * an explicit UTC, which says the template chose it; while it is unset, sample values that name no
 * timezone get a hint (D17).
 *
 * @param {Object}   props
 * @param {Object}   props.mapping The mapping.
 * @param {*[]}      props.values  The sample's values for the mapped key.
 * @param {Function} props.set     Sets a key.
 * @return {JSX.Element} The settings.
 */
export function PublishedAtSettings( { mapping, values, set } ) {
	const tz = str( mapping.tz );
	const zones = [
		{ value: '', label: __( 'Not set (read as UTC)', 'flux-importer' ) },
		{ value: 'UTC', label: __( 'UTC', 'flux-importer' ) },
		{ value: 'site', label: __( 'The site’s timezone', 'flux-importer' ) },
	];
	if ( tz && ! zones.some( ( z ) => z.value === tz ) ) {
		zones.push( { value: tz, label: tz } );
	}
	const zoneless =
		undefined === tz &&
		( values ?? [] )
			.slice( 0, 5 )
			.some( ( v ) => namesNoTimezone( v, str( mapping.format ) ) );
	return (
		<>
			<TextSetting
				label={ __( 'Date format', 'flux-importer' ) }
				help={ __(
					'Luxon tokens, such as yyyy-MM-dd HH:mm:ss, or unix. Leave it empty for ISO 8601 dates.',
					'flux-importer'
				) }
				value={ str( mapping.format ) }
				onCommit={ ( v ) => set( 'format', v ) }
			/>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Timezone', 'flux-importer' ) }
				help={ __(
					'The timezone of dates the source writes without an offset. The site’s timezone is this site’s, not the source’s.',
					'flux-importer'
				) }
				value={ tz ?? '' }
				options={ zones }
				onChange={ ( v ) => set( 'tz', '' === v ? undefined : v ) }
			/>
			{ zoneless ? (
				<p className="flux-imports-dialog__note">
					{ __(
						'These dates have no timezone; they are read as UTC. Choose the source’s timezone.',
						'flux-importer'
					) }
				</p>
			) : null }
		</>
	);
}

/**
 * Comma-separated values; blank ones are dropped, and none at all removes the list.
 *
 * @param {?string} text What was typed.
 * @return {string[]|undefined} The values.
 */
export function parseTokens( text ) {
	const tokens = ( text ?? '' )
		.split( ',' )
		.map( ( s ) => s.trim() )
		.filter( ( s ) => '' !== s );
	return 0 === tokens.length ? undefined : tokens;
}

const listOf = ( v ) =>
	Array.isArray( v ) ? v.filter( ( x ) => 'string' === typeof x ) : undefined;

/**
 * How the engine compares yes and no values (`TemplateValidator::token`).
 *
 * @param {string} token A value.
 * @return {string} The value as compared.
 */
const normal = ( token ) => token.trim().toLowerCase();

/**
 * The values read as yes and as no (`boolean`'s `true` and `false`).
 *
 * @param {Object}   props
 * @param {Object}   props.mapping The mapping.
 * @param {Function} props.set     Sets a key.
 * @return {JSX.Element} The settings.
 */
export function BooleanSettings( { mapping, set } ) {
	// Too many or too long values, or one the other list holds (an unset list counts as the usual ones).
	const check = ( text, usual, other ) => {
		const tokens = parseTokens( text );
		if (
			tokens !== undefined &&
			( tokens.length > TOKENS_MAX ||
				tokens.some( ( s ) => s.length > TOKEN_LENGTH_MAX ) )
		) {
			return sprintf(
				/* translators: 1: the most values, 2: the most characters in each. */
				__(
					'At most %1$s values, each up to %2$s characters.',
					'flux-importer'
				),
				TOKENS_MAX,
				TOKEN_LENGTH_MAX
			);
		}
		const others = new Set( other.map( normal ) );
		const shared = ( tokens ?? usual )
			.map( normal )
			.find( ( s ) => others.has( s ) );
		return undefined === shared
			? null
			: sprintf(
					/* translators: %s: a value such as yes. */
					__( '“%s” is both a yes and a no value.', 'flux-importer' ),
					shared
			  );
	};
	const trues = listOf( mapping.true );
	const falses = listOf( mapping.false );
	const help = __(
		'Separate values with commas. Empty keeps the usual ones.',
		'flux-importer'
	);
	return (
		<>
			<TextSetting
				label={ __( 'Values read as yes', 'flux-importer' ) }
				help={ help }
				value={ trues?.join( ', ' ) }
				check={ ( v ) =>
					check( v, TRUE_TOKENS, falses ?? FALSE_TOKENS )
				}
				onCommit={ ( v ) => set( 'true', parseTokens( v ) ) }
			/>
			<TextSetting
				label={ __( 'Values read as no', 'flux-importer' ) }
				help={ help }
				value={ falses?.join( ', ' ) }
				check={ ( v ) =>
					check( v, FALSE_TOKENS, trues ?? TRUE_TOKENS )
				}
				onCommit={ ( v ) => set( 'false', parseTokens( v ) ) }
			/>
		</>
	);
}

/**
 * A sampled value's text, as the engine reads it; null for an empty or non-scalar value.
 *
 * @param {*} v The value.
 * @return {?string} The text.
 */
function textOf( v ) {
	if ( ! [ 'string', 'number', 'boolean' ].includes( typeof v ) ) {
		return null;
	}
	const text = String( v ).trim();
	return '' === text ? null : text;
}

/**
 * The distinct values of the chosen key's samples, split by `separator` (EmDash `sampleTexts`).
 *
 * @param {Object[]} values    The sample's values for the key.
 * @param {string}   separator The separator.
 * @return {string[]} The texts.
 */
export function sampleTexts( values, separator ) {
	const texts = new Set();
	for ( const value of values ?? [] ) {
		let parts = [ value ];
		if ( Array.isArray( value ) ) {
			parts = value;
		} else if ( 'string' === typeof value ) {
			parts = value.split( separator );
		}
		for ( const part of parts ) {
			const text = textOf( part );
			if ( null !== text && text.length <= MAP_KEY_MAX ) {
				texts.add( text );
			}
		}
	}
	return [ ...texts ];
}

/**
 * `map`: what each source value is written as. A WordPress field has no list of options, so each
 * one is written as typed; empty writes the value as it is (EmDash `ValueMap`).
 *
 * @param {Object}   props
 * @param {Object}   props.mapping The mapping.
 * @param {string[]} props.values  The sampled values.
 * @param {Function} props.set     Sets a key.
 * @return {JSX.Element} The values.
 */
function ValueMap( { mapping, values, set } ) {
	const map =
		mapping.map &&
		'object' === typeof mapping.map &&
		! Array.isArray( mapping.map )
			? mapping.map
			: {};
	// Values the user added: a source may hold values the sample lacks.
	const [ added, setAdded ] = useState( [] );
	const [ draft, setDraft ] = useState( '' );
	const [ tooLong, setTooLong ] = useState( false );
	const rows = [
		...new Set( [ ...values, ...Object.keys( map ), ...added ] ),
	];
	const add = () => {
		const value = draft.trim();
		if ( '' === value ) {
			return;
		}
		const long = value.length > MAP_KEY_MAX;
		setTooLong( long );
		if ( long ) {
			return;
		}
		setAdded( [ ...added, value ] );
		setDraft( '' );
	};
	const write = ( value, option ) => {
		const next = { ...map };
		if ( undefined === option ) {
			delete next[ value ];
		} else {
			next[ value ] = option;
		}
		set( 'map', 0 === Object.keys( next ).length ? undefined : next );
	};
	const longHelp = sprintf(
		/* translators: %s: the most characters. */
		__( 'At most %s characters.', 'flux-importer' ),
		MAP_KEY_MAX
	);
	return (
		<fieldset className="flux-imports-dialog__group">
			<legend>{ __( 'Source values', 'flux-importer' ) }</legend>
			<p className="flux-imports-dialog__note">
				{ __(
					'What each value is written as. Empty writes it as it is.',
					'flux-importer'
				) }
			</p>
			{ rows.map( ( value ) => (
				<TextSetting
					key={ value }
					label={ value }
					maxLength={ MAP_KEY_MAX }
					value={ str( map[ value ] ) }
					onCommit={ ( v ) => write( value, v ) }
				/>
			) ) }
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Add a value', 'flux-importer' ) }
				value={ draft }
				aria-invalid={ tooLong ? true : undefined }
				className={ tooLong ? 'has-error' : undefined }
				help={ tooLong ? longHelp : undefined }
				onChange={ setDraft }
			/>
			<div>
				<Button variant="secondary" onClick={ add }>
					{ __( 'Add', 'flux-importer' ) }
				</Button>
			</div>
		</fieldset>
	);
}

/**
 * A list of options (`multiSelect`): what each value is written as, whether case matters, and the
 * separator that splits one value into several.
 *
 * @param {Object}   props
 * @param {Object}   props.mapping The mapping.
 * @param {Object[]} props.values  The sample's values for the key.
 * @param {Function} props.set     Sets a key.
 * @return {JSX.Element} The settings.
 */
export function MultiSelectSettings( { mapping, values, set } ) {
	const separator = str( mapping.separator ) ?? DEFAULT_SEPARATOR;
	return (
		<>
			<ValueMap
				mapping={ mapping }
				values={ sampleTexts( values, separator ) }
				set={ set }
			/>
			<FlagSetting
				label={ __( 'Ignore case', 'flux-importer' ) }
				name="ignoreCase"
				mapping={ mapping }
				set={ set }
				fallback
			/>
			<SeparatorSetting
				label={ __( 'Separator', 'flux-importer' ) }
				name="separator"
				mapping={ mapping }
				set={ set }
				help={ __(
					'Splits one source value into several. Empty uses a comma.',
					'flux-importer'
				) }
			/>
		</>
	);
}

/**
 * Where an image's alt text comes from: nothing, a source key or an expression (EmDash
 * `SourceInput`). Switching only changes the control; `alt` changes when a key is picked or an
 * expression is written.
 *
 * @param {Object}   props
 * @param {?Object}  props.value  `{from}`, `{expr}` or undefined.
 * @param {string[]} props.keys   The sample's keys.
 * @param {Function} props.onPick Called with `{from}`, `{expr}` or undefined.
 * @return {JSX.Element} The control.
 */
function AltSource( { value, keys, onPick } ) {
	let saved = 'none';
	if ( 'string' === typeof value?.expr ) {
		saved = 'expr';
	} else if ( 'string' === typeof value?.from ) {
		saved = 'key';
	}
	const [ chosen, setChosen ] = useState( saved );
	useEffect( () => setChosen( saved ), [ saved ] );
	const from = str( value?.from ) ?? '';
	const options = [
		{ value: '', label: __( '— Choose a key —', 'flux-importer' ) },
		...keys.map( ( k ) => ( { value: k, label: k } ) ),
	];
	if ( '' !== from && ! keys.includes( from ) ) {
		options.push( { value: from, label: from } );
	}
	return (
		<>
			<RadioControl
				className="flux-imports-dialog__choices"
				label={ __( 'Alt text', 'flux-importer' ) }
				selected={ chosen }
				options={ [
					{ value: 'none', label: __( 'None', 'flux-importer' ) },
					{
						value: 'key',
						label: __( 'Source key', 'flux-importer' ),
					},
					{
						value: 'expr',
						label: __( 'Expression', 'flux-importer' ),
					},
				] }
				onChange={ ( mode ) => {
					setChosen( mode );
					if ( 'none' === mode && undefined !== value ) {
						onPick( undefined );
					}
				} }
			/>
			{ 'key' === chosen ? (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Alt text key', 'flux-importer' ) }
					value={ from }
					options={ options }
					onChange={ ( k ) =>
						onPick( '' === k ? undefined : { from: k } )
					}
				/>
			) : null }
			{ 'expr' === chosen ? (
				<TextSetting
					label={ __( 'Alt text expression', 'flux-importer' ) }
					mono
					value={ str( value?.expr ) }
					onCommit={ ( v ) =>
						onPick( undefined === v ? undefined : { expr: v } )
					}
				/>
			) : null }
		</>
	);
}

/**
 * Downloading the file again on every run (`refresh`, `image` and `file`).
 *
 * @param {Object}   props
 * @param {Object}   props.mapping The mapping.
 * @param {Function} props.set     Sets a key.
 * @return {JSX.Element} The checkbox.
 */
function RefreshSetting( { mapping, set } ) {
	return (
		<FlagSetting
			label={ __(
				'Download the file again on every run',
				'flux-importer'
			) }
			help={ __(
				'Off, a file already imported from the same address is reused.',
				'flux-importer'
			) }
			name="refresh"
			mapping={ mapping }
			set={ set }
			fallback={ false }
		/>
	);
}

/**
 * Whether `baseUrl` takes a text: an absolute http(s) URL without a user name or password.
 *
 * @param {string} text The text.
 * @return {boolean} Whether it does.
 */
export function isBaseUrl( text ) {
	try {
		const url = new URL( text );
		return (
			( 'http:' === url.protocol || 'https:' === url.protocol ) &&
			'' === url.username &&
			'' === url.password
		);
	} catch {
		return false;
	}
}

/**
 * Rich text (`portableText`, written as sanitised HTML on WordPress): the source's format, the
 * address relative links and images are read against, and what happens to images and to markup
 * WordPress removes.
 *
 * @param {Object}   props
 * @param {Object}   props.mapping The mapping.
 * @param {Function} props.set     Sets a key.
 * @return {JSX.Element} The settings.
 */
export function RichTextSettings( { mapping, set } ) {
	return (
		<>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Source format', 'flux-importer' ) }
				value={ mapping.format ?? '' }
				options={ [
					{ value: 'html', label: __( 'HTML', 'flux-importer' ) },
					{
						value: 'markdown',
						label: __( 'Markdown', 'flux-importer' ),
					},
					{
						value: 'text',
						label: __( 'Plain text', 'flux-importer' ),
					},
				] }
				onChange={ ( format ) => {
					set( 'format', format );
				} }
			/>
			<TextSetting
				label={ __( 'Base URL for relative links', 'flux-importer' ) }
				help={ __(
					'Relative links and images are read against it, such as https://shop.example.com/.',
					'flux-importer'
				) }
				value={ str( mapping.baseUrl ) }
				check={ ( v ) =>
					undefined === v || isBaseUrl( v )
						? null
						: __(
								'Enter an absolute http or https address.',
								'flux-importer'
						  )
				}
				onCommit={ ( v ) => set( 'baseUrl', v ) }
			/>
			<ChoiceSetting
				label={ __( 'Images', 'flux-importer' ) }
				name="images"
				mapping={ mapping }
				set={ set }
				fallback="import"
				options={ [
					{
						value: 'import',
						label: __( 'Import them', 'flux-importer' ),
					},
					{
						value: 'skip',
						label: __( 'Skip them', 'flux-importer' ),
					},
				] }
			/>
			<ChoiceSetting
				label={ __(
					'When an image cannot be imported',
					'flux-importer'
				) }
				name="imageErrors"
				mapping={ mapping }
				set={ set }
				fallback="drop"
				options={ [
					{
						value: 'drop',
						label: __( 'Leave it out', 'flux-importer' ),
					},
					{
						value: 'fail',
						label: __( 'Fail the record', 'flux-importer' ),
					},
				] }
			/>
			<ChoiceSetting
				label={ __( 'Markup WordPress removes', 'flux-importer' ) }
				name="unknownMarkup"
				mapping={ mapping }
				set={ set }
				fallback="warn"
				options={ [
					{ value: 'warn', label: __( 'Warn', 'flux-importer' ) },
					{
						value: 'fail',
						label: __( 'Fail the record', 'flux-importer' ),
					},
				] }
			/>
		</>
	);
}

/**
 * Linked posts (`reference`): how a value names a post and, except for a post's parent, the
 * separator that splits it into several.
 *
 * @param {Object}   props
 * @param {Object}   props.mapping The mapping.
 * @param {Function} props.set     Sets a key.
 * @param {boolean}  props.several Whether the field links several posts.
 * @return {JSX.Element} The settings.
 */
export function ReferenceSettings( { mapping, set, several } ) {
	return (
		<>
			<ChoiceSetting
				label={ __( 'Match by', 'flux-importer' ) }
				help={ __(
					'Links posts of the same post type. Import key finds the post an import created from a record with that key.',
					'flux-importer'
				) }
				name="match"
				mapping={ mapping }
				set={ set }
				fallback="id"
				options={ [
					{ value: 'id', label: __( 'Post ID', 'flux-importer' ) },
					{ value: 'slug', label: __( 'Slug', 'flux-importer' ) },
					{
						value: 'key',
						label: __( 'Import key', 'flux-importer' ),
					},
				] }
			/>
			{ several ? (
				<SeparatorSetting
					label={ __( 'Separator', 'flux-importer' ) }
					name="separator"
					mapping={ mapping }
					set={ set }
					help={ __(
						'Splits a value into several posts. Empty means a comma.',
						'flux-importer'
					) }
				/>
			) : null }
		</>
	);
}

/**
 * A field mapping's settings for its type; none for `text`, `slug` and `blocks`.
 *
 * @param {Object}   props
 * @param {string}   props.type    The mapping type.
 * @param {string}   props.name    The field (`post_date`, `meta:price`).
 * @param {string}   props.entity  The target's entity.
 * @param {Object}   props.mapping The mapping.
 * @param {Object[]} props.values  The sample's values for the mapped key.
 * @param {string[]} props.keys    The sample's keys.
 * @param {Function} props.set     Sets a key.
 * @return {?JSX.Element} The settings.
 */
export function FieldSettings( {
	type,
	name,
	entity,
	mapping,
	values,
	keys,
	set,
} ) {
	switch ( type ) {
		case 'number':
			return <NumberSettings mapping={ mapping } set={ set } />;
		case 'date':
			// A post's date takes a date; every other target holds the text `output` writes.
			return (
				<DateSettings
					mapping={ mapping }
					set={ set }
					output={ ! ( 'post' === entity && 'post_date' === name ) }
				/>
			);
		case 'boolean':
			return <BooleanSettings mapping={ mapping } set={ set } />;
		case 'multiSelect':
			return (
				<MultiSelectSettings
					mapping={ mapping }
					values={ values }
					set={ set }
				/>
			);
		case 'json':
			return (
				<FlagSetting
					label={ __( 'Parse text as JSON', 'flux-importer' ) }
					name="parse"
					mapping={ mapping }
					set={ set }
					fallback
				/>
			);
		case 'reference':
			return (
				<ReferenceSettings
					mapping={ mapping }
					set={ set }
					several={ 'post_parent' !== name }
				/>
			);
		case 'image':
			return (
				<>
					<AltSource
						value={ mapping.alt }
						keys={ keys }
						onPick={ ( alt ) => set( 'alt', alt ) }
					/>
					<RefreshSetting mapping={ mapping } set={ set } />
				</>
			);
		case 'file':
			return <RefreshSetting mapping={ mapping } set={ set } />;
		case 'portableText':
			return <RichTextSettings mapping={ mapping } set={ set } />;
		default:
			return null;
	}
}

/**
 * A taxonomy's settings (`taxonomies.<name>`): how terms are matched, the separators, and whether
 * missing terms are created. The grammar refuses equal separators, for flat taxonomies too.
 *
 * @param {Object}   props
 * @param {Object}   props.mapping      The mapping.
 * @param {boolean}  props.hierarchical Whether the taxonomy has parents (categories do).
 * @param {Function} props.set          Sets a key.
 * @return {JSX.Element} The settings.
 */
export function TaxonomySettings( { mapping, hierarchical, set } ) {
	const separator = str( mapping.separator ) ?? DEFAULT_SEPARATOR;
	const hierarchy = str( mapping.hierarchy ) ?? DEFAULT_HIERARCHY;
	return (
		<>
			<ChoiceSetting
				label={ __( 'Match terms by', 'flux-importer' ) }
				name="match"
				mapping={ mapping }
				set={ set }
				fallback="slug"
				options={ [
					{ value: 'slug', label: __( 'Slug', 'flux-importer' ) },
					{ value: 'label', label: __( 'Name', 'flux-importer' ) },
				] }
			/>
			<SeparatorSetting
				label={ __( 'Term separator', 'flux-importer' ) }
				name="separator"
				mapping={ mapping }
				set={ set }
				help={ __(
					'Splits one source value into several terms. Empty uses a comma.',
					'flux-importer'
				) }
				check={ ( v ) => {
					if ( ( v ?? DEFAULT_SEPARATOR ) !== hierarchy ) {
						return null;
					}
					return hierarchical
						? __(
								'The term separator must differ from the path separator.',
								'flux-importer'
						  )
						: sprintf(
								/* translators: %s: the path character, such as /. */
								__(
									'The term separator cannot be %s, the path character.',
									'flux-importer'
								),
								hierarchy
						  );
				} }
			/>
			{ hierarchical ? (
				<SeparatorSetting
					label={ __( 'Path separator', 'flux-importer' ) }
					name="hierarchy"
					mapping={ mapping }
					set={ set }
					help={ __(
						'Splits a term into its parents, as in Kitchen/Mugs. Empty uses /.',
						'flux-importer'
					) }
					check={ ( v ) =>
						( v ?? DEFAULT_HIERARCHY ) === separator
							? __(
									'The path separator must differ from the term separator.',
									'flux-importer'
							  )
							: null
					}
				/>
			) : null }
			<FlagSetting
				label={ __( 'Create missing terms', 'flux-importer' ) }
				help={ __(
					'Off, a record naming a term the site doesn’t have fails.',
					'flux-importer'
				) }
				name="create"
				mapping={ mapping }
				set={ set }
				fallback={ false }
			/>
		</>
	);
}
