import { Button, SelectControl, TextControl } from '@wordpress/components';
import { Fragment, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useWizard } from '../context.js';
import { pageData } from '../api.js';
import { REQUIRED, rowLabel, typeLabel, typesFor } from '../fields.js';
import { mappingFor, rowOf } from '../state.js';
import { sampleText } from '../source/HowToRead.jsx';
import { LayoutPicker } from './LayoutPicker.jsx';

const EXPR = '__expr';
const LAYOUT = '__layout';

/** The badge of a row's origin. */
const ORIGINS = () => ( {
	name: __( 'Name', 'flux-importer' ),
	ai: __( 'AI', 'flux-importer' ),
	template: __( 'Template', 'flux-importer' ),
} );

/**
 * What a row's Value from select shows for its mapping.
 *
 * @param {?Object} mapping The mapping.
 * @return {string} The select's value.
 */
function valueOf( mapping ) {
	if ( ! mapping ) {
		return '';
	}
	if ( 'blocks' === mapping.type ) {
		return LAYOUT;
	}
	if ( undefined !== mapping.expr ) {
		return EXPR;
	}
	return mapping.from ?? '';
}

/**
 * A row's mapping for a choice of its Value from select.
 *
 * @param {Object}  template The draft.
 * @param {string}  row      The row id.
 * @param {string}  choice   A source key, `__expr` or `__layout`.
 * @param {?Object} current  The mapping now.
 * @return {Object} The mapping.
 */
function mappingOfChoice( template, row, choice, current ) {
	if ( LAYOUT === choice ) {
		return { type: 'blocks' };
	}
	if ( EXPR !== choice ) {
		return mappingFor( template, row, choice, current );
	}
	const base = mappingFor( template, row, '', current );
	delete base.from;
	return { ...base, expr: current?.expr ?? '' };
}

/**
 * Whether a row's values are never shown (Ruling 28): a password's.
 *
 * @param {string} row The row id.
 * @return {boolean} Whether they are hidden.
 */
const secret = ( row ) => 'field:user_pass' === row;

/**
 * A row's Details (spec §4.2): where its value comes from, its mapping type and that type's
 * settings, and the values the sample holds for it. A password's values read "[set]".
 *
 * @param {Object} props
 * @param {string} props.row   The row id.
 * @param {string} props.label The row's label.
 * @param {string} props.id    The region's id.
 * @return {JSX.Element} The details.
 */
function Details( { row, label, id } ) {
	const { state, dispatch } = useWizard();
	const { template, sample } = state;
	const entity = template.target?.entity ?? 'post';
	const mapping = rowOf( template, row );
	const isField = row.startsWith( 'field:' );
	const name = row.slice( 6 );
	const set = ( next ) =>
		dispatch( { type: 'rowSet', row, mapping: next, origin: 'user' } );

	let values = [];
	if ( mapping?.from ) {
		values =
			sample?.columns?.find( ( c ) => c.key === mapping.from )?.values ??
			[];
	}
	const shown = values.slice( 0, 5 ).map( ( v ) => {
		const text = sampleText( v );
		if ( '' === text ) {
			return __( 'empty', 'flux-importer' );
		}
		return secret( row ) ? __( '[set]', 'flux-importer' ) : text;
	} );

	let source = __( 'Not mapped', 'flux-importer' );
	if ( mapping?.from ) {
		source = sprintf(
			/* translators: %s: a source key. */
			__( 'The source key %s', 'flux-importer' ),
			mapping.from
		);
	} else if ( 'blocks' === mapping?.type ) {
		source = __( 'A block layout', 'flux-importer' );
	} else if ( undefined !== mapping?.expr ) {
		source = __( 'An expression', 'flux-importer' );
	}

	return (
		<section
			id={ id }
			className="flux-wizard-details"
			aria-labelledby={ `${ id }-title` }
		>
			<h3 id={ `${ id }-title` } className="flux-wizard-section__title">
				{ sprintf(
					/* translators: %s: a field's label. */
					__( 'Details: %s', 'flux-importer' ),
					label
				) }
			</h3>
			<p>
				<strong>{ __( 'Value from', 'flux-importer' ) }</strong>
				<br />
				{ source }
			</p>
			{ isField && mapping && 'blocks' !== mapping.type ? (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Mapping type', 'flux-importer' ) }
					value={ mapping.type }
					options={ typesFor( entity, name )
						.filter( ( t ) => 'blocks' !== t )
						.map( ( t ) => ( {
							value: t,
							label: typeLabel( t ),
						} ) ) }
					onChange={ ( type ) => {
						const next = { type };
						if ( undefined !== mapping.expr ) {
							next.expr = mapping.expr;
						} else {
							next.from = mapping.from;
						}
						if ( 'portableText' === type ) {
							next.format = 'html';
						}
						if ( 'reference' === type && 'post_parent' === name ) {
							// A feed names a parent by its key far more often than by a post ID.
							next.match = 'key';
						}
						set( next );
					} }
				/>
			) : null }
			{ 'portableText' === mapping?.type ? (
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
					onChange={ ( format ) => set( { ...mapping, format } ) }
				/>
			) : null }
			{ 'date' === mapping?.type ? (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Date format', 'flux-importer' ) }
					help={ __(
						'Luxon tokens, such as dd/MM/yyyy. Leave it empty for ISO 8601 dates.',
						'flux-importer'
					) }
					value={ mapping.format ?? '' }
					onChange={ ( format ) => {
						const next = { ...mapping, format };
						if ( '' === format ) {
							delete next.format;
						}
						set( next );
					} }
				/>
			) : null }
			{ 'reference' === mapping?.type ? (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Match by', 'flux-importer' ) }
					help={ __(
						'Links posts of the same post type. Import key finds the post an import created from a record with that key.',
						'flux-importer'
					) }
					value={ mapping.match ?? 'id' }
					options={ [
						{
							value: 'id',
							label: __( 'Post ID', 'flux-importer' ),
						},
						{ value: 'slug', label: __( 'Slug', 'flux-importer' ) },
						{
							value: 'key',
							label: __( 'Import key', 'flux-importer' ),
						},
					] }
					onChange={ ( match ) => {
						const next = { ...mapping, match };
						if ( 'id' === match ) {
							delete next.match;
						}
						set( next );
					} }
				/>
			) : null }
			{ 'reference' === mapping?.type && 'post_parent' !== name ? (
				<TextControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Separator', 'flux-importer' ) }
					help={ __(
						'Splits a value into several posts. Empty means a comma.',
						'flux-importer'
					) }
					maxLength={ 10 }
					value={ mapping.separator ?? '' }
					onChange={ ( separator ) => {
						const next = { ...mapping, separator };
						if ( '' === separator ) {
							delete next.separator;
						}
						set( next );
					} }
				/>
			) : null }
			{ mapping?.from ? (
				<div>
					<strong>{ __( 'Sample values', 'flux-importer' ) }</strong>
					{ 0 === shown.length ? (
						<p className="description">
							{ __(
								'The sample has no value here.',
								'flux-importer'
							) }
						</p>
					) : (
						<ul className="flux-wizard-details__values">
							{ shown.map( ( text, i ) => (
								<li key={ i }>{ text }</li>
							) ) }
						</ul>
					) }
				</div>
			) : null }
		</section>
	);
}

/**
 * Add a custom field: a post meta key, or an ACF field when ACF is active.
 *
 * @param {Object}   props
 * @param {boolean}  props.acf   Whether ACF is active.
 * @param {Function} props.onAdd Called with the row id.
 * @return {JSX.Element} The form.
 */
function AddField( { acf, onAdd } ) {
	const [ kind, setKind ] = useState( 'meta' );
	const [ key, setKey ] = useState( '' );
	const trimmed = key.trim();
	return (
		<div className="flux-wizard-addfield">
			{ acf ? (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Kind of field', 'flux-importer' ) }
					value={ kind }
					options={ [
						{
							value: 'meta',
							label: __( 'Custom field', 'flux-importer' ),
						},
						{
							value: 'acf',
							label: __( 'ACF field', 'flux-importer' ),
						},
					] }
					onChange={ setKind }
				/>
			) : null }
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={
					'acf' === kind
						? __( 'ACF field name', 'flux-importer' )
						: __( 'Custom field key', 'flux-importer' )
				}
				value={ key }
				onChange={ setKey }
			/>
			<Button
				variant="secondary"
				disabled={ '' === trimmed }
				onClick={ () => {
					onAdd( `field:${ kind }:${ trimmed }` );
					setKey( '' );
				} }
			>
				{ __( 'Add a custom field', 'flux-importer' ) }
			</Button>
		</div>
	);
}

/**
 * The fields table (spec §4.2): Field, Value from, Type; a field's name opens its Details. The
 * Content row offers a block layout; an expression gets its own input under its row.
 *
 * @param {Object}   props
 * @param {string[]} props.rows  The row ids.
 * @param {Object}   props.names Labels by taxonomy name.
 * @param {Function} props.onAdd Adds a custom row.
 * @return {JSX.Element} The table and Details.
 */
export function Fields( { rows, names, onAdd } ) {
	const { state, dispatch } = useWizard();
	const { template, sample, meta } = state;
	const [ open, setOpen ] = useState( null );
	const entity = template.target?.entity ?? 'post';
	const keys = ( sample?.columns ?? [] ).map( ( c ) => c.key );
	const required = [
		'key',
		...( REQUIRED[ entity ] ?? [] ).map( ( n ) => `field:${ n }` ),
	];
	const origins = ORIGINS();
	const shownOpen = rows.includes( open ) ? open : null;

	const choose = ( row, choice ) => {
		if ( '' === choice ) {
			dispatch( { type: 'rowCleared', row } );
			return;
		}
		const current = rowOf( template, row );
		dispatch( {
			type: 'rowSet',
			row,
			mapping: mappingOfChoice( template, row, choice, current ),
			origin: 'user',
		} );
	};

	return (
		<div className="flux-wizard-map">
			<div className="flux-wizard-map__table">
				<table className="wp-list-table widefat striped flux-wizard-fields">
					<thead>
						<tr>
							<th scope="col" className="column-primary">
								{ __( 'Field', 'flux-importer' ) }
							</th>
							<th scope="col">
								{ __( 'Value from', 'flux-importer' ) }
							</th>
							<th scope="col">
								{ __( 'Type', 'flux-importer' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ rows.map( ( row ) => {
							const label = rowLabel( entity, row, names );
							const mapping = rowOf( template, row );
							const value = valueOf( mapping );
							const isContent =
								'post' === entity &&
								'field:post_content' === row;
							const options = [
								{
									value: '',
									label:
										'key' === row
											? __(
													'— Choose a key —',
													'flux-importer'
											  )
											: __(
													'— Not mapped —',
													'flux-importer'
											  ),
								},
								...keys.map( ( k ) => ( {
									value: k,
									label: k,
								} ) ),
							];
							if (
								mapping?.from &&
								! keys.includes( mapping.from )
							) {
								options.push( {
									value: mapping.from,
									label: mapping.from,
								} );
							}
							options.push( {
								value: EXPR,
								label: __( 'Expression…', 'flux-importer' ),
							} );
							if ( isContent ) {
								options.push( {
									value: LAYOUT,
									label: __(
										'A block layout',
										'flux-importer'
									),
								} );
							}
							const origin = meta[ row ]?.origin;
							const detailsId = `flux-wizard-details-${ row.replace(
								/[^A-Za-z0-9_-]/g,
								'-'
							) }`;
							return (
								<Fragment key={ row }>
									{ /* `is-expanded` keeps every cell showing on a phone, where core's list-table rules show the primary column only. */ }
									<tr
										className={
											shownOpen === row
												? 'is-expanded is-selected'
												: 'is-expanded'
										}
									>
										<td className="column-primary">
											<Button
												variant="link"
												className="flux-wizard-fields__name"
												aria-expanded={
													shownOpen === row
												}
												aria-controls={
													shownOpen === row
														? detailsId
														: undefined
												}
												onClick={ () =>
													setOpen(
														shownOpen === row
															? null
															: row
													)
												}
											>
												{ label }
											</Button>
											{ required.includes( row ) ? (
												<span className="flux-wizard-required">
													{ __(
														'(required)',
														'flux-importer'
													) }
												</span>
											) : null }
											{ mapping && origins[ origin ] ? (
												<span className="flux-wizard-badge">
													{ origins[ origin ] }
												</span>
											) : null }
										</td>
										<td
											data-colname={ __(
												'Value from',
												'flux-importer'
											) }
										>
											<SelectControl
												__nextHasNoMarginBottom
												__next40pxDefaultSize
												hideLabelFromVision
												label={ sprintf(
													/* translators: %s: a field's label. */
													__(
														'Value for %s',
														'flux-importer'
													),
													label
												) }
												value={ value }
												options={ options }
												onChange={ ( choice ) =>
													choose( row, choice )
												}
											/>
										</td>
										<td
											data-colname={ __(
												'Type',
												'flux-importer'
											) }
										>
											{ mapping?.type
												? typeLabel( mapping.type )
												: '—' }
										</td>
									</tr>
									{ EXPR === value ? (
										<tr className="flux-wizard-fields__more is-expanded">
											<td colSpan={ 3 }>
												<TextControl
													__nextHasNoMarginBottom
													__next40pxDefaultSize
													label={ sprintf(
														/* translators: %s: a field's label. */
														__(
															'Expression for %s',
															'flux-importer'
														),
														label
													) }
													help={ __(
														'JSONata, read against each record, such as name & " " & sku.',
														'flux-importer'
													) }
													value={ mapping.expr ?? '' }
													onChange={ ( expr ) =>
														dispatch( {
															type: 'rowSet',
															row,
															mapping: {
																...mapping,
																expr,
															},
															origin: 'user',
														} )
													}
												/>
											</td>
										</tr>
									) : null }
									{ LAYOUT === value ? (
										<tr className="flux-wizard-fields__more is-expanded">
											<td colSpan={ 3 }>
												<LayoutPicker
													pattern={
														mapping.layout
															?.pattern ?? ''
													}
													onChange={ ( pattern ) =>
														dispatch( {
															type: 'rowSet',
															row,
															mapping: pattern
																? {
																		type: 'blocks',
																		layout: {
																			pattern,
																		},
																  }
																: {
																		type: 'blocks',
																  },
															origin: 'user',
														} )
													}
												/>
											</td>
										</tr>
									) : null }
								</Fragment>
							);
						} ) }
					</tbody>
				</table>
				<AddField
					acf={ pageData().acf }
					onAdd={ ( row ) => {
						onAdd( row );
						setOpen( row );
					} }
				/>
			</div>
			{ shownOpen ? (
				<Details
					row={ shownOpen }
					label={ rowLabel( entity, shownOpen, names ) }
					id={ `flux-wizard-details-${ shownOpen.replace(
						/[^A-Za-z0-9_-]/g,
						'-'
					) }` }
				/>
			) : (
				<p className="description flux-wizard-details is-empty">
					{ __(
						'Choose a field’s name to see its details and sample values.',
						'flux-importer'
					) }
				</p>
			) }
		</div>
	);
}
