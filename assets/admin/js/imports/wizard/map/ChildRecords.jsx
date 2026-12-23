import { Button, SelectControl } from '@wordpress/components';
import { useEffect } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { useWizard } from '../context.js';
import { coreLabel } from '../fields.js';
import {
	arrayPaths,
	CHILD_FORMATS,
	childColumns,
	childTargets,
	MAX_CHILD_MAPS,
	newChildMap,
	parentOptions,
} from './children.js';

/**
 * A column's field in words.
 *
 * @param {string} name The field.
 * @return {string} Its label.
 */
const targetLabel = ( name ) =>
	name.startsWith( 'meta:' )
		? sprintf(
				/* translators: %s: a custom field's key. */
				__( 'Custom field %s', 'flux-importer' ),
				name.slice( 5 )
		  )
		: coreLabel( 'post', name );

/**
 * The text of a child key mapping, for its select.
 *
 * @param {Object} key The key mapping.
 * @return {string} The value.
 */
const keyValue = ( key ) =>
	undefined === key?.expr
		? `from:${ key?.from ?? '' }`
		: `expr:${ key.expr }`;

/**
 * One child map: where its children are written, their key, the field that links each to its
 * parent, the field each column writes, and what happens to a child that leaves its parent.
 *
 * @param {Object}   props
 * @param {string}   props.name     The map's name.
 * @param {Object}   props.map      The map.
 * @param {Function} props.onChange Called with the changed map, or null to remove it.
 * @return {JSX.Element} The map.
 */
function ChildMap( { name, map, onChange } ) {
	const { state, destinations } = useWizard();
	const { template } = state;
	const columns = childColumns( state.sample?.records ?? [], map.from ?? '' );
	const others = Object.entries( template.children ?? {} )
		.filter( ( [ n ] ) => n !== name )
		.map( ( [ , m ] ) => m.target?.postType );
	const postTypes = destinations.postTypes.filter(
		( t ) =>
			t.slug === map.target?.postType ||
			( t.slug !== template.target?.postType &&
				! others.includes( t.slug ) )
	);
	// The field each column writes now, by column.
	const written = {};
	for ( const [ field, mapping ] of Object.entries( map.fields ?? {} ) ) {
		if ( 'string' === typeof mapping?.from ) {
			written[ mapping.from ] = field;
		}
	}
	const keyOptions = [
		...( undefined === map.key?.expr
			? []
			: [
					{
						value: keyValue( map.key ),
						label: sprintf(
							/* translators: %s: an expression, such as $parent.id & '-' & id. */
							__( 'Expression: %s', 'flux-importer' ),
							map.key.expr
						),
					},
			  ] ),
		...columns.map( ( c ) => ( {
			value: `from:${ c.key }`,
			label: c.key,
		} ) ),
	];
	if ( ! keyOptions.some( ( o ) => o.value === keyValue( map.key ) ) ) {
		keyOptions.unshift( {
			value: keyValue( map.key ),
			label: map.key?.from ?? '',
		} );
	}

	const setColumn = ( column, target ) => {
		const fields = { ...( map.fields ?? {} ) };
		const was = written[ column ];
		const mapping = was
			? fields[ was ]
			: {
					type:
						'number' ===
						typeof columns.find( ( c ) => c.key === column )?.value
							? 'number'
							: 'text',
					from: column,
			  };
		if ( was ) {
			delete fields[ was ];
		}
		if ( '' !== target ) {
			// A field holds one column: the column that wrote it before gives it up.
			fields[ target ] = mapping;
		}
		onChange( { ...map, fields } );
	};

	return (
		<fieldset className="flux-imports-dialog__group flux-wizard-children__map">
			<legend>
				{ sprintf(
					/* translators: 1: a child map's name, 2: the path its children are read from. */
					__( '%1$s, from %2$s', 'flux-importer' ),
					name,
					map.from ?? map.expr ?? ''
				) }
			</legend>
			<div className="flux-wizard-options__grid">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Import children as', 'flux-importer' ) }
					value={ map.target?.postType ?? '' }
					options={ [
						{
							value: '',
							label: __( '— Choose —', 'flux-importer' ),
						},
						...postTypes.map( ( t ) => ( {
							value: t.slug,
							label: t.label,
						} ) ),
					] }
					onChange={ ( postType ) =>
						onChange( {
							...map,
							target: { entity: 'post', postType },
						} )
					}
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Child key', 'flux-importer' ) }
					help={ __(
						'Keys must be unique in the import: joining the parent’s key keeps the same child key under two parents apart.',
						'flux-importer'
					) }
					value={ keyValue( map.key ) }
					options={ keyOptions }
					onChange={ ( value ) =>
						onChange( {
							...map,
							key: value.startsWith( 'expr:' )
								? { expr: value.slice( 5 ) }
								: { from: value.slice( 5 ) },
						} )
					}
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __(
						'Link to the parent through',
						'flux-importer'
					) }
					value={ map.parent ?? '' }
					options={ parentOptions( template, map ) }
					onChange={ ( parent ) => onChange( { ...map, parent } ) }
				/>
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __(
						'When a child leaves its record',
						'flux-importer'
					) }
					value={ map.missing ?? 'leave' }
					options={ [
						{
							value: 'leave',
							label: __( 'Leave it', 'flux-importer' ),
						},
						{
							value: 'unpublish',
							label: __( 'Unpublish it', 'flux-importer' ),
						},
						{
							value: 'trash',
							label: __(
								'Move it to the Trash',
								'flux-importer'
							),
						},
					] }
					onChange={ ( missing ) => {
						const next = { ...map, missing };
						if ( 'leave' === missing ) {
							delete next.missing;
							delete next.maxPercent;
						}
						onChange( next );
					} }
				/>
			</div>
			{ columns.length > 0 ? (
				<table className="wp-list-table widefat striped flux-wizard-children__fields">
					<thead>
						<tr>
							<th scope="col">
								{ __( 'Child field', 'flux-importer' ) }
							</th>
							<th scope="col">
								{ __( 'Writes', 'flux-importer' ) }
							</th>
						</tr>
					</thead>
					<tbody>
						{ columns.map( ( { key } ) => (
							<tr key={ key }>
								<th scope="row">{ key }</th>
								<td>
									<SelectControl
										__nextHasNoMarginBottom
										__next40pxDefaultSize
										hideLabelFromVision
										label={ sprintf(
											/* translators: %s: a child item's field. */
											__(
												'Field %s writes',
												'flux-importer'
											),
											key
										) }
										value={ written[ key ] ?? '' }
										options={ [
											{
												value: '',
												label: __(
													'Leave it out',
													'flux-importer'
												),
											},
											...childTargets( key ).map(
												( target ) => ( {
													value: target,
													label: targetLabel(
														target
													),
												} )
											),
										] }
										onChange={ ( target ) =>
											setColumn( key, target )
										}
									/>
								</td>
							</tr>
						) ) }
					</tbody>
				</table>
			) : null }
			<Button
				variant="secondary"
				isDestructive
				onClick={ () => onChange( null ) }
			>
				{ sprintf(
					/* translators: %s: a child map's name. */
					__( 'Remove %s', 'flux-importer' ),
					name
				) }
			</Button>
		</fieldset>
	);
}

/**
 * Child records (`template-format.md` §13, EmDash Task 42): the arrays of each record imported as
 * posts of their own, linked to the record's post. Shown for a post target read from JSON, JSONL or
 * XML; a template that can't have children loses them.
 *
 * @return {?JSX.Element} The section.
 */
export function ChildRecords() {
	const { state, dispatch, destinations } = useWizard();
	const { template } = state;
	const format = template.source?.format ?? 'csv';
	const able =
		'post' === ( template.target?.entity ?? 'post' ) &&
		CHILD_FORMATS.includes( format );
	const children = template.children ?? {};
	const names = Object.keys( children );

	useEffect( () => {
		if ( ! able && names.length > 0 ) {
			dispatch( { type: 'childrenChanged', children: undefined } );
		}
	}, [ able, names.length, dispatch ] );

	if ( ! able ) {
		return null;
	}
	const read = new Set( Object.values( children ).map( ( m ) => m.from ) );
	const paths = arrayPaths( state.sample?.records ?? [] ).filter(
		( p ) => ! read.has( p )
	);
	const set = ( next ) =>
		dispatch( {
			type: 'childrenChanged',
			children: Object.keys( next ).length > 0 ? next : undefined,
		} );

	return (
		<fieldset className="flux-wizard-options flux-wizard-children">
			<legend className="flux-wizard-section__title">
				{ __( 'Child records', 'flux-importer' ) }
			</legend>
			<p className="description">
				{ __(
					'Import a list inside each record, such as a course’s sessions, as posts of their own, each linked to its record’s post.',
					'flux-importer'
				) }
			</p>
			{ names.map( ( name ) => (
				<ChildMap
					key={ name }
					name={ name }
					map={ children[ name ] }
					onChange={ ( map ) => {
						const next = { ...children };
						if ( null === map ) {
							delete next[ name ];
						} else {
							next[ name ] = map;
						}
						set( next );
					} }
				/>
			) ) }
			{ names.length < MAX_CHILD_MAPS && paths.length > 0 ? (
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Add child records from', 'flux-importer' ) }
					value=""
					options={ [
						{
							value: '',
							label: __( '— Choose —', 'flux-importer' ),
						},
						...paths.map( ( p ) => ( { value: p, label: p } ) ),
					] }
					onChange={ ( path ) => {
						if ( '' === path ) {
							return;
						}
						const { name, map } = newChildMap(
							template,
							path,
							state.sample?.records ?? [],
							destinations.postTypes
						);
						set( { ...children, [ name ]: map } );
					} }
				/>
			) : null }
			{ 0 === names.length && 0 === paths.length ? (
				<p className="description">
					{ __(
						'The sample’s records hold no list of objects to import as children.',
						'flux-importer'
					) }
				</p>
			) : null }
		</fieldset>
	);
}
