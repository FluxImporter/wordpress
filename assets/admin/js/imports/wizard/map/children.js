import { __, sprintf } from '@wordpress/i18n';

/** The most child maps a template has (`template-format.md` §13). */
export const MAX_CHILD_MAPS = 2;

/** The source formats whose records can hold children: CSV and XLSX records are flat (§13.1). */
export const CHILD_FORMATS = [ 'json', 'jsonl', 'xml' ];

/** The post fields a child's column can write, besides a custom field of its own name. */
const CORE_CHILD_FIELDS = [ 'post_title', 'post_content', 'post_excerpt' ];

/** A column read as the child's title when the sample has one of these names. */
const TITLE_NAMES = [ 'title', 'name', 'label' ];

/** A column read as the child's own key when the sample has one of these names. */
const KEY_NAMES = [ 'id', 'key', 'code', 'sku', 'ref' ];

const isObject = ( value ) =>
	null !== value && 'object' === typeof value && ! Array.isArray( value );

/**
 * The items of a record's value as children read them: a list's objects, or one object (XML reads a
 * single repeated element as an object, §13.1).
 *
 * @param {*} value The value.
 * @return {Object[]} The items.
 */
function itemsOf( value ) {
	if ( Array.isArray( value ) ) {
		return value.filter( isObject );
	}
	return isObject( value ) ? [ value ] : [];
}

/**
 * The paths of the sample's records that hold a list of objects, the arrays a child map can read: the
 * record's own keys, then the keys of an object it holds (`details.sessions`).
 *
 * @param {Object[]} records The sample's records.
 * @return {string[]} The paths, in the order the sample first has them.
 */
export function arrayPaths( records = [] ) {
	const found = [];
	const note = ( path, value ) => {
		if (
			Array.isArray( value ) &&
			value.some( isObject ) &&
			! found.includes( path )
		) {
			found.push( path );
		}
	};
	for ( const record of records ) {
		if ( ! isObject( record ) ) {
			continue;
		}
		for ( const [ key, value ] of Object.entries( record ) ) {
			note( key, value );
			if ( isObject( value ) ) {
				for ( const [ inner, deeper ] of Object.entries( value ) ) {
					note( `${ key }.${ inner }`, deeper );
				}
			}
		}
	}
	return found;
}

/**
 * The value at a dotted path of a record.
 *
 * @param {Object} record The record.
 * @param {string} path   The path.
 * @return {*} The value, or undefined.
 */
function at( record, path ) {
	return path
		.split( '.' )
		.reduce(
			( v, part ) => ( isObject( v ) ? v[ part ] : undefined ),
			record
		);
}

/**
 * The columns of the children at a path: every key an item has, in the order first seen, with the
 * first value the sample has for it.
 *
 * @param {Object[]} records The sample's records.
 * @param {string}   path    The children's path.
 * @return {{key: string, value: *}[]} The columns.
 */
export function childColumns( records = [], path = '' ) {
	const columns = new Map();
	for ( const record of records ) {
		for ( const item of itemsOf( at( record, path ) ) ) {
			for ( const [ key, value ] of Object.entries( item ) ) {
				if ( ! columns.has( key ) && ! isObject( value ) ) {
					columns.set( key, value );
				}
			}
		}
	}
	return [ ...columns ].map( ( [ key, value ] ) => ( { key, value } ) );
}

/**
 * A child map's name made of its path: its last part, in the form a map name takes
 * (`^[a-z][a-z0-9_]{0,62}$`), not one the template already has.
 *
 * @param {string}   path  The children's path.
 * @param {string[]} taken The names the template has.
 * @return {string} The name.
 */
export function mapName( path, taken = [] ) {
	let name = ( path.split( '.' ).pop() ?? '' )
		.toLowerCase()
		.replace( /[^a-z0-9_]+/g, '_' )
		.replace( /^[^a-z]+/, '' )
		.slice( 0, 60 );
	if ( '' === name ) {
		name = 'children';
	}
	let candidate = name;
	for ( let n = 2; taken.includes( candidate ); n++ ) {
		candidate = `${ name }_${ n }`;
	}
	return candidate;
}

/**
 * The key proposed for a child: its own key column joined to its parent's key
 * (`$parent.id & '-' & id`), so the same child key under two parents stays two children (§13.2).
 * Without a key column, the first column is read.
 *
 * @param {Object}   parentKey The template's `key`.
 * @param {string[]} columns   The child's columns.
 * @return {?Object} The key mapping, or null without columns.
 */
export function proposedKey( parentKey, columns ) {
	const own =
		columns.find( ( c ) => KEY_NAMES.includes( c.toLowerCase() ) ) ??
		columns[ 0 ];
	if ( undefined === own ) {
		return null;
	}
	const from = parentKey?.from;
	if ( 'string' === typeof from && /^[A-Za-z_][\w]*$/.test( from ) ) {
		return { expr: `$parent.${ from } & '-' & ${ own }` };
	}
	return { from: own };
}

/**
 * The field a child's column writes by default: the title for a column named like one, a custom field
 * of its own name otherwise.
 *
 * @param {string}  column The column.
 * @param {boolean} titled Whether another column already writes the title.
 * @return {string} The field.
 */
export function defaultTarget( column, titled ) {
	return ! titled && TITLE_NAMES.includes( column.toLowerCase() )
		? 'post_title'
		: `meta:${ column }`;
}

/**
 * The fields a child's column can write.
 *
 * @param {string} column The column.
 * @return {string[]} The fields.
 */
export const childTargets = ( column ) => [
	...CORE_CHILD_FIELDS,
	`meta:${ column }`,
];

/**
 * A new child map for the array at `path`: the first post type no other map or the template writes,
 * a key joined to the parent's, each column mapped, and a custom field holding the parent's ID.
 *
 * @param {Object}   template  The template.
 * @param {string}   path      The children's path.
 * @param {Object[]} records   The sample's records.
 * @param {Object[]} postTypes The site's post types.
 * @return {{name: string, map: Object}} The map and its name.
 */
export function newChildMap( template, path, records, postTypes ) {
	const children = template.children ?? {};
	const used = [
		template.target?.postType,
		...Object.values( children ).map( ( m ) => m.target?.postType ),
	];
	const postType =
		postTypes.find( ( t ) => ! used.includes( t.slug ) )?.slug ?? '';
	const columns = childColumns( records, path );
	const fields = {};
	let titled = false;
	for ( const { key, value } of columns ) {
		const target = defaultTarget( key, titled );
		titled = titled || 'post_title' === target;
		fields[ target ] = {
			type: 'number' === typeof value ? 'number' : 'text',
			from: key,
		};
	}
	const key = proposedKey(
		template.key,
		columns.map( ( c ) => c.key )
	) ?? { from: 'id' };
	const parentType = template.target?.postType ?? 'post';
	return {
		name: mapName( path, Object.keys( children ) ),
		map: {
			from: path,
			target: { entity: 'post', postType },
			key,
			fields,
			parent: `meta:_${ parentType }_id`,
		},
	};
}

/**
 * The fields a child map's parent link can be: a custom field named after the parent's post type, or
 * the post's parent, and the link the map has when it is another.
 *
 * @param {Object} template The template.
 * @param {Object} map      The child map.
 * @return {{value: string, label: string}[]} The options.
 */
export function parentOptions( template, map ) {
	const meta = `meta:_${ template.target?.postType ?? 'post' }_id`;
	const options = [
		{
			value: meta,
			label: sprintf(
				/* translators: %s: a custom field's key. */
				__( 'Custom field %s', 'flux-importer' ),
				meta.slice( 5 )
			),
		},
		{ value: 'post_parent', label: __( 'Post parent', 'flux-importer' ) },
	];
	if ( map.parent && ! options.some( ( o ) => o.value === map.parent ) ) {
		options.unshift( { value: map.parent, label: map.parent } );
	}
	return options;
}

/**
 * Why Map can't go on with these child maps, or null: each map needs a post type (WordPress writes
 * a child to a post type of its own, §13).
 *
 * @param {Object} template The template.
 * @return {?string} The sentence.
 */
export function childBlocker( template ) {
	for ( const [ name, map ] of Object.entries( template.children ?? {} ) ) {
		if ( ! map.target?.postType ) {
			return sprintf(
				/* translators: %s: a child map's name, such as sessions. */
				__(
					'Choose a post type for the child records %s',
					'flux-importer'
				),
				name
			);
		}
	}
	return null;
}
