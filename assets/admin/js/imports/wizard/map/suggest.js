import { __, _n, sprintf } from '@wordpress/i18n';
import {
	CORE,
	PUBLISHED_AT,
	coreLabel,
	isHintedReference,
	namesFor,
	normalise,
	referenceMatchOf,
	suggestable,
} from '../fields.js';
import { keyOf, mappingFor, rowOf, withRow } from '../state.js';

/**
 * Whether the Map step lists a post's Date (`post_date`): only for a template that maps it. New
 * templates map the Published date instead (template-format.md §11), which never schedules and
 * carries over to EmDash.
 *
 * @param {Object} template The draft.
 * @return {boolean} Whether it does.
 */
export const listsPostDate = ( template ) =>
	undefined !== template.fields?.post_date;

/**
 * The rows the Map step lists for the draft's target (spec §4.2): Key, Slug, the entity's core
 * fields (a post's Published date where its Date was, and the Date only when the draft maps it),
 * the post type's taxonomies, and the custom fields the draft maps.
 *
 * @param {Object}   template   The draft.
 * @param {Object[]} taxonomies The site's taxonomies (`{slug, label, post_types}`).
 * @return {string[]} The row ids.
 */
export function rowsOf( template, taxonomies ) {
	const entity = template.target?.entity ?? 'post';
	const rows = [ 'key', 'slug' ];
	for ( const name of CORE[ entity ] ?? [] ) {
		if ( 'post' === entity && 'post_date' === name ) {
			rows.push( PUBLISHED_AT );
			if ( ! listsPostDate( template ) ) {
				continue;
			}
		}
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

/** What a Portable Text mapping of an HTML key reads with (`connectors.md` §2.8, `suggest.html`). */
const HTML_OPTIONS = { format: 'html', images: 'import', imageErrors: 'drop' };

/**
 * A row's mapping of `key` as the provider's hints say to read it: a key whose values are HTML,
 * mapped to a post's content or by a Portable Text mapping, is read as Portable Text from HTML,
 * with its images imported; a lookup that links posts is a reference matched as the provider's
 * references are (`referenceMatch`; `connectors.md` §2.8).
 *
 * @param {string} row     The row id.
 * @param {Object} mapping The mapping.
 * @param {string} key     The source key.
 * @param {Object} hints   The provider form's `suggest`.
 * @return {Object} The mapping.
 */
function hinted( row, mapping, key, hints ) {
	if (
		row.startsWith( 'field:' ) &&
		isHintedReference( row.slice( 6 ), hints )
	) {
		return {
			...mapping,
			type: 'reference',
			match: referenceMatchOf( hints ),
		};
	}
	const html = Array.isArray( hints?.html ) ? hints.html : [];
	const content =
		'field:post_content' === row || 'portableText' === mapping?.type;
	return content && html.includes( key )
		? { ...mapping, type: 'portableText', ...HTML_OPTIONS }
		: mapping;
}

/**
 * Name matching (spec §4.3): each empty row whose names match a source key gets that key. A key is
 * given to one row at most, the first that wants it. A field matched by its own name or label is
 * settled, as EmDash's exact-name match is (Ruling 51): the AI is not asked about it. The source's
 * provider can name its import key (`connectors.md` §2.8, `suggest.key`): an empty Key takes it,
 * settled, when the sample has it; and the keys whose values are HTML (`suggest.html`), which a
 * Portable Text mapping reads as HTML with its images imported. With the provider's
 * `referenceMatch`, a post's Parent is matched too, as a reference with that match, as EmDash
 * matches a reference field (it is never sent to the AI). A quoted JSON key (one holding a dot) is
 * mapped with `expr`.
 *
 * @param {Object}   template   The draft.
 * @param {string[]} keys       The sample's keys.
 * @param {Object[]} taxonomies The site's taxonomies.
 * @param {Object}   [hints]    The provider form's `suggest`: `{ key?, referenceMatch?, html? }`.
 * @return {Array[]} `[row, mapping, 'name', settled]` for each match.
 */
export function byName( template, keys, taxonomies, hints = {} ) {
	const byNorm = new Map();
	for ( const key of keys ) {
		const n = normalise( key );
		if ( ! byNorm.has( n ) ) {
			byNorm.set( n, key );
		}
	}
	const format = template.source?.format;
	const used = new Set(
		[ template.key, template.slug, template.publishedAt ]
			.map( ( m ) => keyOf( m, keys, format ) )
			.filter( Boolean )
	);
	for ( const m of Object.values( template.fields ?? {} ) ) {
		if ( keyOf( m, keys, format ) ) {
			used.add( keyOf( m, keys, format ) );
		}
	}
	const out = [];
	const hintedKey = hints?.key;
	if (
		null === rowOf( template, 'key' ) &&
		'string' === typeof hintedKey &&
		keys.includes( hintedKey ) &&
		! used.has( hintedKey )
	) {
		used.add( hintedKey );
		out.push( [
			'key',
			mappingFor( template, 'key', hintedKey ),
			'name',
			true,
		] );
	}
	for ( const row of rowsOf( template, taxonomies ) ) {
		if (
			null !== rowOf( template, row ) ||
			out.some( ( [ done ] ) => done === row )
		) {
			continue;
		}
		const tax = row.startsWith( 'taxonomy:' )
			? taxonomies.find( ( t ) => `taxonomy:${ t.slug }` === row )
			: null;
		for ( const name of namesFor( row, tax, hints ) ) {
			const key = byNorm.get( name );
			if ( key && ! used.has( key ) ) {
				used.add( key );
				out.push( [
					row,
					hinted( row, mappingFor( template, row, key ), key, hints ),
					'name',
					settles( template, row, key ),
				] );
				break;
			}
		}
	}
	return out;
}

/**
 * Whether a key settles a field row: it is the field's own name or label (EmDash's exact-name rule).
 *
 * @param {Object} template The draft.
 * @param {string} row      The row id.
 * @param {string} key      The source key.
 * @return {boolean} Whether it does.
 */
function settles( template, row, key ) {
	if ( ! row.startsWith( 'field:' ) ) {
		return false;
	}
	const name = row.slice( 6 );
	const own = name.includes( ':' )
		? name.slice( name.indexOf( ':' ) + 1 )
		: name;
	const label = coreLabel( template.target?.entity ?? 'post', name );
	const n = normalise( key );
	return '' !== n && ( n === normalise( own ) || n === normalise( label ) );
}

/**
 * What `ai/suggest-mappings` is sent (parity slice 13): the draft's kept mappings (those made by hand
 * or from a template, and the fields name matching settled), the custom fields the step lists, the key
 * column, the sample, the keys the source's provider says hold HTML, and how its references match.
 *
 * @param {Object}   base    The draft before name matching.
 * @param {Array[]}  named   Name matching's rows.
 * @param {string[]} rows    The rows the step lists.
 * @param {Object}   sample  The sample (`columns`, `records`).
 * @param {string}   format  The source format.
 * @param {Object}   [hints] The provider form's `suggest`: its `html` keys are sent, so an AI
 *                           mapping of one reads it as HTML too, and its `referenceMatch`.
 * @return {Object} The request.
 */
export function aiRequest( base, named, rows, sample, format, hints = {} ) {
	const fields = { ...( base.fields ?? {} ) };
	const taxonomies = { ...( base.taxonomies ?? {} ) };
	const keys = ( sample?.columns ?? [] ).map( ( c ) => c.key );
	let keyColumn = keyOf( base.key, keys, format ) ?? null;
	let key = base.key;
	for ( const [ row, mapping, , settled ] of named ) {
		if ( 'key' === row ) {
			keyColumn = keyColumn ?? keyOf( mapping, keys, format );
			// The provider's own key is kept, so the AI doesn't propose another.
			key = settled ? mapping : key;
		} else if ( row.startsWith( 'taxonomy:' ) ) {
			taxonomies[ row.slice( 9 ) ] = mapping;
		} else if ( settled && row.startsWith( 'field:' ) ) {
			fields[ row.slice( 6 ) ] = mapping;
		}
	}
	const target = base.target ?? { entity: 'post' };
	return {
		target,
		template: {
			...( key ? { key } : {} ),
			...( base.slug ? { slug: base.slug } : {} ),
			fields,
			taxonomies,
		},
		custom: rows
			.filter( ( r ) => r.startsWith( 'field:' ) && r.includes( ':', 6 ) )
			.map( ( r ) => r.slice( 6 ) )
			.filter( ( name ) => ! fields[ name ] ),
		key_column: keyColumn,
		...( Array.isArray( hints?.html ) && hints.html.length > 0
			? { html: hints.html }
			: {} ),
		...( null === referenceMatchOf( hints )
			? {}
			: { reference_match: referenceMatchOf( hints ) } ),
		sample: {
			format,
			keys,
			records: ( sample?.records ?? [] ).slice( 0, 20 ),
		},
	};
}

/**
 * The rows of an `ai/suggest-mappings` answer, merged over name matching as EmDash merges them: an
 * AI item is final for its field, an empty one included; a row name matching filled from a key the AI
 * took is emptied, then name matching fills the rows left with the keys left.
 *
 * @param {Object}   answer     The answer.
 * @param {Object}   template   The draft now.
 * @param {Object}   meta       Where each row came from.
 * @param {string[]} keys       The sample's keys.
 * @param {Object[]} taxonomies The site's taxonomies.
 * @param {Object}   [hints]    The provider form's `suggest`.
 * @return {Array[]} `[row, mapping or null, origin]`.
 */
export function fromAi( answer, template, meta, keys, taxonomies, hints = {} ) {
	const format = template.source?.format;
	const out = [];
	const answered = new Set();
	const taken = new Set();
	const add = ( row, mapping ) => {
		out.push( [ row, mapping, 'ai' ] );
		answered.add( row );
		if ( keyOf( mapping, keys, format ) ) {
			taken.add( keyOf( mapping, keys, format ) );
		}
	};
	// A quoted JSON key comes as `expr` (`FieldMappingSuggester`).
	for ( const row of [ 'key', 'slug' ] ) {
		const source = keyOf( answer?.template?.[ row ], keys, format );
		if ( source ) {
			add( row, mappingFor( template, row, source ) );
		}
	}
	const entity = template.target?.entity ?? 'post';
	for ( const item of answer?.fields ?? [] ) {
		// The server never sends a lookup to the AI (Ruling 58); an answer for one is not applied.
		if ( ! suggestable( entity, String( item?.field ?? '' ) ) ) {
			continue;
		}
		// A post's Date isn't listed for a new template: the Published date takes its place.
		if (
			'post' === entity &&
			'post_date' === item?.field &&
			! listsPostDate( template )
		) {
			continue;
		}
		add(
			`field:${ item.field }`,
			answer.template?.fields?.[ item.field ] ?? null
		);
	}
	let next = template;
	for ( const [ row, mapping ] of out ) {
		if ( 'user' !== meta[ row ]?.origin ) {
			next = withRow( next, row, mapping );
		}
	}
	for ( const [ row, info ] of Object.entries( meta ) ) {
		const from = keyOf( rowOf( next, row ), keys, format );
		if (
			'name' === info?.origin &&
			! answered.has( row ) &&
			from &&
			taken.has( from )
		) {
			out.push( [ row, null, 'ai' ] );
			next = withRow( next, row, null );
		}
	}
	for ( const [ row, mapping ] of byName( next, keys, taxonomies, hints ) ) {
		if ( ! answered.has( row ) ) {
			out.push( [ row, mapping, 'name' ] );
		}
	}
	return out;
}

/**
 * The AI warnings of a suggestion in plain words, as EmDash says them; never the provider's text.
 *
 * @param {Object[]} warnings `{ code, count? }`.
 * @return {string[]} One sentence each, for the codes it knows.
 */
export function aiNotes( warnings = [] ) {
	const fixed = {
		ai_not_configured: __(
			'AI suggestions are not set up completely, so only name matching was used.',
			'flux-importer'
		),
		ai_key_unavailable: __(
			'The AI provider’s key cannot be read, so only name matching was used.',
			'flux-importer'
		),
		ai_url_blocked: __(
			'The AI provider’s address is not allowed, so only name matching was used.',
			'flux-importer'
		),
		ai_payload_too_large: __(
			'The sample was too large to send for AI suggestions, so only name matching was used.',
			'flux-importer'
		),
		ai_rate_limited: __(
			'The hourly limit of AI suggestions is reached, so only name matching was used.',
			'flux-importer'
		),
		ai_timeout: __(
			'The AI provider did not answer in time, so only name matching was used.',
			'flux-importer'
		),
		ai_auth_failed: __(
			'The AI provider refused the key, so only name matching was used.',
			'flux-importer'
		),
		ai_billing: __(
			'The AI provider asks for payment or credit, so only name matching was used.',
			'flux-importer'
		),
		ai_provider_rate_limited: __(
			'The AI provider is limiting requests, so only name matching was used.',
			'flux-importer'
		),
		ai_provider_rejected: __(
			'The AI provider rejected the request, so only name matching was used.',
			'flux-importer'
		),
		ai_provider_error: __(
			'The AI provider failed, so only name matching was used.',
			'flux-importer'
		),
		ai_refused: __(
			'The AI provider declined to suggest a mapping, so only name matching was used.',
			'flux-importer'
		),
		ai_truncated: __(
			'The AI provider’s answer was cut short, so only name matching was used.',
			'flux-importer'
		),
		ai_invalid_output: __(
			'The AI provider’s answer could not be used, so only name matching was used.',
			'flux-importer'
		),
	};
	const counted = ( code, n ) => {
		switch ( code ) {
			case 'ai_unknown_field':
				/* translators: %s: how many AI suggestions. */
				return _n(
					'%s AI suggestion named a field that does not exist and was dropped.',
					'%s AI suggestions named fields that do not exist and were dropped.',
					n,
					'flux-importer'
				);
			case 'ai_duplicate_field':
				/* translators: %s: how many AI suggestions. */
				return _n(
					'%s AI suggestion repeated a field and was dropped.',
					'%s AI suggestions repeated a field and were dropped.',
					n,
					'flux-importer'
				);
			case 'ai_unknown_key':
				/* translators: %s: how many AI suggestions. */
				return _n(
					'%s AI suggestion named a source key that does not exist and was dropped.',
					'%s AI suggestions named source keys that do not exist and were dropped.',
					n,
					'flux-importer'
				);
			case 'ai_duplicate_key':
				/* translators: %s: how many AI suggestions. */
				return _n(
					'%s AI suggestion reused a source key and was dropped.',
					'%s AI suggestions reused a source key and were dropped.',
					n,
					'flux-importer'
				);
			case 'ai_option_dropped':
				/* translators: %s: how many options. */
				return _n(
					'%s option the AI suggested is not allowed and was dropped.',
					'%s options the AI suggested are not allowed and were dropped.',
					n,
					'flux-importer'
				);
			default:
				return null;
		}
	};
	const out = [];
	for ( const { code, count } of warnings ) {
		if ( fixed[ code ] ) {
			out.push( fixed[ code ] );
			continue;
		}
		const n = Number( count ?? 0 );
		const text = n > 0 ? counted( code, n ) : null;
		if ( text ) {
			out.push( sprintf( text, n ) );
		}
	}
	return out;
}
