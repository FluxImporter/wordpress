import { CORE, namesFor, normalise, suggestable } from '../fields.js';
import { mappingFor, rowOf } from '../state.js';

/**
 * The rows the Map step lists for the draft's target (spec §4.2): Key, Slug, the entity's core
 * fields, the post type's taxonomies, and the custom fields the draft maps.
 *
 * @param {Object}   template   The draft.
 * @param {Object[]} taxonomies The site's taxonomies (`{slug, label, post_types}`).
 * @return {string[]} The row ids.
 */
export function rowsOf( template, taxonomies ) {
	const entity = template.target?.entity ?? 'post';
	const rows = [ 'key', 'slug' ];
	for ( const name of CORE[ entity ] ?? [] ) {
		rows.push( `field:${ name }` );
	}
	if ( 'post' === entity ) {
		for ( const t of taxonomies ) {
			if ( ( t.post_types ?? [] ).includes( template.target.postType ) ) {
				rows.push( `taxonomy:${ t.slug }` );
			}
		}
		for ( const name of Object.keys( template.taxonomies ?? {} ) ) {
			if ( ! rows.includes( `taxonomy:${ name }` ) ) {
				rows.push( `taxonomy:${ name }` );
			}
		}
	}
	for ( const name of Object.keys( template.fields ?? {} ) ) {
		if ( ! rows.includes( `field:${ name }` ) ) {
			rows.push( `field:${ name }` );
		}
	}
	return rows;
}

/**
 * Name matching (spec §4.3): each empty row whose names match a source key gets that key. A key is
 * given to one row at most, the first that wants it.
 *
 * @param {Object}   template   The draft.
 * @param {string[]} keys       The sample's keys.
 * @param {Object[]} taxonomies The site's taxonomies.
 * @return {Array[]} `[row, mapping, 'name']` for each match.
 */
export function byName( template, keys, taxonomies ) {
	const byNorm = new Map();
	for ( const key of keys ) {
		const n = normalise( key );
		if ( ! byNorm.has( n ) ) {
			byNorm.set( n, key );
		}
	}
	const used = new Set(
		[ template.key?.from, template.slug?.from ].filter( Boolean )
	);
	for ( const m of Object.values( template.fields ?? {} ) ) {
		if ( m?.from ) {
			used.add( m.from );
		}
	}
	const out = [];
	for ( const row of rowsOf( template, taxonomies ) ) {
		if ( null !== rowOf( template, row ) ) {
			continue;
		}
		const tax = row.startsWith( 'taxonomy:' )
			? taxonomies.find( ( t ) => `taxonomy:${ t.slug }` === row )
			: null;
		for ( const name of namesFor( row, tax ) ) {
			const key = byNorm.get( name );
			if ( key && ! used.has( key ) ) {
				used.add( key );
				out.push( [ row, mappingFor( template, row, key ), 'name' ] );
				break;
			}
		}
	}
	return out;
}

/** The rewrite's destination names that are spelled otherwise in a template (template-format.md §3). */
const OLD_NAMES = {
	post_name: 'slug',
	term_name: 'field:name',
	term_slug: 'slug',
	term_description: 'field:description',
};

/**
 * The rows of an `ai/suggest-mappings` answer, in the rewrite's vocabulary (`meta_<k>`, `tax_<t>`,
 * `unique_fields`, `title_source`), as template rows.
 *
 * @param {Object} answer   The answer.
 * @param {Object} template The draft.
 * @return {Array[]} `[row, mapping, 'ai']`.
 */
export function fromAi( answer, template ) {
	const entity = template.target?.entity ?? 'post';
	const out = [];
	const add = ( row, key ) => {
		if ( row && key && ! out.some( ( [ r ] ) => r === row ) ) {
			out.push( [ row, mappingFor( template, row, key ), 'ai' ] );
		}
	};
	add( 'key', answer?.unique_fields?.[ 0 ] );
	if ( 'post' === entity ) {
		add( 'field:post_title', answer?.title_source );
	} else if ( 'term' === entity ) {
		add( 'field:name', answer?.title_source );
	}
	for ( const m of answer?.mappings ?? [] ) {
		const dest = String( m.destination ?? '' );
		let row = null;
		if ( dest.startsWith( 'meta_' ) && dest.length > 5 ) {
			row = `field:meta:${ dest.slice( 5 ) }`;
		} else if ( dest.startsWith( 'tax_' ) && 'post' === entity ) {
			row = `taxonomy:${ dest.slice( 4 ) }`;
		} else if ( OLD_NAMES[ dest ] ) {
			row = OLD_NAMES[ dest ];
		} else if (
			( CORE[ entity ] ?? [] ).includes( dest ) &&
			suggestable( entity, dest )
		) {
			row = `field:${ dest }`;
		}
		add( row, m.source );
	}
	return out;
}
