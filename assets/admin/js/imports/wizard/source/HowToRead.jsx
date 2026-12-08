import {
	Button,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useId, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { updateSource } from '../api.js';
import { useWizard } from '../context.js';
import { delimiterOptions, formatOptions, xmlRecordsPath } from './formats.js';
import { failure, Problem } from './tabs.jsx';

/** Keys the Sample table lists at most (EmDash shows the first 200). */
const KEYS_SHOWN = 200;
/** Values shown per key. */
const VALUES_SHOWN = 5;

/**
 * A text input that commits on blur or Enter, so the sample is read once per change, not per key.
 * While its text is refused, it commits even text equal to the value, which clears the error.
 *
 * @param {Object}   props
 * @param {string}   props.label    The label.
 * @param {string}   props.help     The help line.
 * @param {string}   props.value    The committed value.
 * @param {Function} props.onCommit Called with the typed text.
 * @param {?string}  props.error    Why the text is refused.
 * @param {string=}  props.type     The input's type: `text`, or `number`.
 * @param {number=}  props.min      A number's least value.
 * @param {number=}  props.max      A number's greatest value.
 * @return {JSX.Element} The input.
 */
export function CommitField( {
	label,
	help,
	value,
	onCommit,
	error = null,
	type = 'text',
	min,
	max,
} ) {
	const [ text, setText ] = useState( value );
	useEffect( () => setText( value ), [ value ] );
	const id = `flux-wizard-field-${ useId() }`;
	return (
		<div className="flux-wizard-field">
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ label }
				help={ help }
				type={ type }
				min={ min }
				max={ max }
				value={ text }
				aria-invalid={ error ? true : undefined }
				aria-describedby={ error ? `${ id }-error` : undefined }
				onChange={ setText }
				onBlur={ () => ( text !== value || error ) && onCommit( text ) }
				onKeyDown={ ( e ) => {
					// Refused text is committed again, even when it is back to the value.
					if ( 'Enter' === e.key && ( text !== value || error ) ) {
						onCommit( text );
					}
				} }
			/>
			{ error ? (
				<p id={ `${ id }-error` } className="flux-wizard-field__error">
					{ error }
				</p>
			) : null }
		</div>
	);
}

/**
 * Asks the admin to confirm a file connector's format (`connectors.md` §1): the wizard proposed
 * it from the file's extension, with the same choices as an upload. Confirm, or choosing another
 * format, takes the question away; until then Next waits.
 *
 * @param {Object}   props
 * @param {Object}   props.ask    `{ proposed, named }`.
 * @param {Function} props.onSure Confirms it.
 * @return {JSX.Element} The question.
 */
function ConfirmFormat( { ask, onSure } ) {
	const label =
		formatOptions().find( ( o ) => o.value === ask.proposed )?.label ??
		ask.proposed;
	return (
		<div className="notice notice-warning inline flux-imports-notice flux-wizard-confirm">
			<p>
				{ ask.named
					? sprintf(
							/* translators: %s: a format such as CSV. */
							__(
								'The file is read as %s, from its extension. Is that its format? Choose another one under Format if not.',
								'flux-importer'
							),
							label
					  )
					: sprintf(
							/* translators: %s: a format such as CSV. */
							__(
								"The file's name doesn't say its format, so it is read as %s. Is that its format? Choose another one under Format if not.",
								'flux-importer'
							),
							label
					  ) }{ ' ' }
				<Button variant="secondary" onClick={ onSure }>
					{ sprintf(
						/* translators: %s: a format such as CSV. */
						__( 'Yes, it is %s', 'flux-importer' ),
						label
					) }
				</Button>
			</p>
		</div>
	);
}

/**
 * How to read it (spec §3): the format, and the settings of that format, then the Row filter.
 * Each change reads the sample again.
 *
 * @return {JSX.Element} The settings.
 */
export function HowToRead() {
	const { state, dispatch } = useWizard();
	const block = state.template.source;
	const [ xmlError, setXmlError ] = useState( null );
	const [ kept, setKept ] = useState( null );
	// A saved source keeps the delimiter, so its scheduled runs read the file the same way.
	const keepDelimiter = ( delimiter ) => {
		if ( 'saved' !== state.source?.kind ) {
			return;
		}
		setKept( null );
		updateSource( state.source.id, { delimiter: delimiter || null } ).catch(
			( e ) =>
				setKept(
					sprintf(
						/* translators: %s: why the change was refused. */
						__(
							'The saved source did not keep this delimiter: %s',
							'flux-importer'
						),
						failure( e )
					)
				)
		);
	};
	const set = ( patch ) => {
		const next = { ...block, ...patch };
		for ( const [ k, v ] of Object.entries( next ) ) {
			if ( undefined === v || '' === v ) {
				delete next[ k ];
			}
		}
		dispatch( { type: 'sourceBlockChanged', sourceBlock: next } );
	};

	return (
		<fieldset className="flux-wizard-read">
			<legend>
				<h3 className="flux-wizard-section">
					{ __( 'How to read it', 'flux-importer' ) }
				</h3>
			</legend>
			{ state.source?.formatToConfirm ? (
				<ConfirmFormat
					ask={ state.source.formatToConfirm }
					onSure={ () => dispatch( { type: 'formatConfirmed' } ) }
				/>
			) : null }
			<div className="flux-wizard-read__grid">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Format', 'flux-importer' ) }
					value={ block.format }
					options={ formatOptions() }
					onChange={ ( format ) =>
						dispatch( {
							type: 'sourceBlockChanged',
							sourceBlock: {
								format,
								...( block.filter
									? { filter: block.filter }
									: {} ),
							},
						} )
					}
				/>
				{ 'csv' === block.format ? (
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Delimiter', 'flux-importer' ) }
						value={ state.delimiter }
						options={ delimiterOptions() }
						onChange={ ( delimiter ) => {
							dispatch( {
								type: 'sourceBlockChanged',
								sourceBlock: block,
								delimiter,
							} );
							keepDelimiter( delimiter );
						} }
					/>
				) : null }
				{ kept ? <Problem text={ kept } /> : null }
				{ 'json' === block.format ? (
					<CommitField
						label={ __( 'Records path', 'flux-importer' ) }
						help={ __(
							'Where the records are: dot-separated keys, e.g. data.products. Leave empty for a top-level list.',
							'flux-importer'
						) }
						value={ block.records ?? '' }
						onCommit={ ( records ) =>
							set( { records: records.trim() } )
						}
					/>
				) : null }
				{ 'xml' === block.format ? (
					<CommitField
						label={ __( 'Records path (XPath)', 'flux-importer' ) }
						help={ __(
							'Where the records are: element names from the root, e.g. /feed/item.',
							'flux-importer'
						) }
						value={ block.records ? `/${ block.records }` : '' }
						error={ xmlError }
						onCommit={ ( typed ) => {
							const records = xmlRecordsPath( typed );
							if ( null === records ) {
								setXmlError(
									__(
										'Use element names from the root, such as /feed/item.',
										'flux-importer'
									)
								);
								return;
							}
							setXmlError( null );
							set( { records } );
						} }
					/>
				) : null }
				{ 'xlsx' === block.format ? (
					<>
						<CommitField
							label={ __( 'Sheet', 'flux-importer' ) }
							help={ __(
								'A sheet name, or its number from 1. Leave empty for the first sheet.',
								'flux-importer'
							) }
							value={
								undefined === block.sheet
									? ''
									: String( block.sheet )
							}
							onCommit={ ( sheet ) => {
								const t = sheet.trim();
								set( {
									sheet: /^[1-9]\d*$/.test( t )
										? Number( t )
										: t,
								} );
							} }
						/>
						<CommitField
							label={ __( 'Header row', 'flux-importer' ) }
							help={ __(
								'The row that holds the column names. Leave empty for row 1.',
								'flux-importer'
							) }
							value={
								undefined === block.headerRow
									? ''
									: String( block.headerRow )
							}
							onCommit={ ( row ) => {
								const t = row.trim();
								set( {
									headerRow: /^[1-9]\d*$/.test( t )
										? Number( t )
										: undefined,
								} );
							} }
						/>
					</>
				) : null }
				<CommitField
					label={ __( 'Row filter', 'flux-importer' ) }
					help={ __(
						'Optional. A JSONata expression. Only records it is true for are imported.',
						'flux-importer'
					) }
					value={ block.filter ?? '' }
					onCommit={ ( filter ) => set( { filter: filter.trim() } ) }
				/>
			</div>
		</fieldset>
	);
}

/**
 * What a key's values look like: Number, Date or Text.
 *
 * @param {Array} values The values.
 * @return {string} The words.
 */
function looksLike( values ) {
	const shown = values.filter(
		( v ) => null !== v && undefined !== v && '' !== v
	);
	if ( 0 === shown.length ) {
		return __( 'Empty', 'flux-importer' );
	}
	if (
		shown.every(
			( v ) =>
				'number' === typeof v || /^-?\d+([.,]\d+)?$/.test( String( v ) )
		)
	) {
		return __( 'Number', 'flux-importer' );
	}
	if (
		shown.every( ( v ) =>
			/^\d{1,4}[-/.]\d{1,2}[-/.]\d{1,4}([ T]\d{1,2}:\d{2}.*)?$/.test(
				String( v )
			)
		)
	) {
		return __( 'Date', 'flux-importer' );
	}
	if ( shown.every( ( v ) => 'object' === typeof v ) ) {
		return __( 'List or object', 'flux-importer' );
	}
	return __( 'Text', 'flux-importer' );
}

/**
 * A sampled value as the table shows it.
 *
 * @param {*} value The value.
 * @return {string} The text.
 */
export function sampleText( value ) {
	if ( null === value || undefined === value ) {
		return '';
	}
	const text =
		'object' === typeof value ? JSON.stringify( value ) : String( value );
	return text.length > 60 ? `${ text.slice( 0, 59 ) }…` : text;
}

/**
 * The Sample (StepSource.dc.html): its format and size, then each key, what it looks like and its
 * first values.
 *
 * @return {JSX.Element} The sample, or its state.
 */
export function Sample() {
	const { state, sampling } = useWizard();
	const { sample } = state;
	// The key mapped to a password is never shown (spec §4.2, Ruling 28).
	const fields = state.template.fields ?? {};
	const secret =
		'user' === state.template.target?.entity
			? fields.user_pass?.from ?? null
			: null;
	if ( sampling.waiting ) {
		return (
			<p className="description">
				{ __(
					'Enter the records path to read the sample.',
					'flux-importer'
				) }
			</p>
		);
	}
	if ( sampling.error ) {
		return <Problem text={ failure( sampling.error ) } />;
	}
	if ( null === sample ) {
		return (
			<p role="status" className="flux-wizard-busy">
				<Spinner />
				{ __( 'Reading the sample', 'flux-importer' ) }
			</p>
		);
	}
	if ( 0 === sample.records.length ) {
		return (
			<div className="notice notice-warning inline flux-imports-notice">
				<p>
					<strong>
						{ __( 'No records were found', 'flux-importer' ) }
					</strong>{ ' ' }
					{ __(
						'Check the records path, or the file itself.',
						'flux-importer'
					) }
				</p>
			</div>
		);
	}
	const n = sample.records.length;
	const keys = sample.columns.length;
	const shown = sample.columns.slice( 0, KEYS_SHOWN );
	return (
		<section
			className="flux-wizard-sample"
			aria-labelledby="flux-wizard-sample"
		>
			<h3 id="flux-wizard-sample" className="flux-wizard-section">
				{ __( 'Sample', 'flux-importer' ) }
			</h3>
			<p className="description">
				{ sprintf(
					/* translators: 1: a number of records, with "+" when there are more, 2: a number of keys. */
					__( '%1$s · %2$s', 'flux-importer' ),
					sample.more
						? sprintf(
								/* translators: %s: a number of records. */
								__( '%s+ records', 'flux-importer' ),
								formatNumber( n )
						  )
						: sprintf(
								/* translators: %s: a number of records. */
								_n(
									'%s record',
									'%s records',
									n,
									'flux-importer'
								),
								formatNumber( n )
						  ),
					sprintf(
						/* translators: %s: a number of keys. */
						_n( '%s key', '%s keys', keys, 'flux-importer' ),
						formatNumber( keys )
					)
				) }
			</p>
			<table className="wp-list-table widefat striped flux-wizard-sample__table">
				<thead>
					<tr>
						<th scope="col" className="column-primary">
							{ __( 'Key', 'flux-importer' ) }
						</th>
						<th scope="col">
							{ __( 'Looks like', 'flux-importer' ) }
						</th>
						<th scope="col">
							{ __( 'First values', 'flux-importer' ) }
						</th>
					</tr>
				</thead>
				<tbody>
					{ shown.map( ( column ) => (
						<tr key={ column.key } className="is-expanded">
							<td className="column-primary">
								<code>{ column.key }</code>
							</td>
							<td
								data-colname={ __(
									'Looks like',
									'flux-importer'
								) }
							>
								{ looksLike( column.values ) }
							</td>
							<td
								className="flux-wizard-sample__values"
								data-colname={ __(
									'First values',
									'flux-importer'
								) }
							>
								{ column.key === secret
									? __( '[set]', 'flux-importer' )
									: column.values
											.slice( 0, VALUES_SHOWN )
											.map( sampleText )
											.filter( Boolean )
											.join( ' · ' ) }
							</td>
						</tr>
					) ) }
				</tbody>
			</table>
			{ keys > KEYS_SHOWN ? (
				<p className="description">
					{ sprintf(
						/* translators: 1: keys shown, 2: keys in all. */
						__(
							'Showing %1$s of %2$s keys. Every key can be mapped in the next step.',
							'flux-importer'
						),
						formatNumber( KEYS_SHOWN ),
						formatNumber( keys )
					) }
				</p>
			) : null }
		</section>
	);
}
