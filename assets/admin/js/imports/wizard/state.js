import { __, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../ui/format.js';
import {
	carries,
	guarded,
	guardedFilter,
	guardOf,
	publishes,
	withoutGuard,
} from '../publishWarning.js';
import {
	CORE,
	PUBLISHED_AT,
	REQUIRED,
	defaultType,
	rowLabel,
} from './fields.js';

/**
 * The wizard's state (spec §1): a template plus a source reference. `template` is the draft in the
 * shared template format with WordPress targets; Source edits its `source` block, Map the rest.
 * `source` names the upload or the saved source the dry run reads, and `dryRunJobId` the dry run
 * Preview made. Every change to the draft adds one to `generation` and discards the dry run (EmDash:
 * "Any change after Preview discards the dry run").
 */

export const STEPS = [ 'source', 'map', 'preview', 'run' ];

/** `rules.owner`'s rule (`TemplateValidator::OWNER_PATTERN`): at most 100 characters. */
const OWNER_MAX = 100;

/** `rules.owner` (`TemplateValidator::OWNER_PATTERN`, EmDash `OWNER_PATTERN`). */
export const OWNER_PATTERN = /^[A-Za-z0-9._:-]{1,100}$/;

export const initialState = {
	step: 'source',
	template: {
		version: 1,
		source: { format: 'csv' },
		target: { entity: 'post', postType: 'post' },
		fields: {},
	},
	/**
	 * `{ kind: 'upload' | 'saved', id, label, bytes, paged?, formatToConfirm? }`, or null. A saved
	 * source's `paged` is the format, records path and paging its last fetch here was made with
	 * (`pagedBlockOf`), or absent for page 1 only. A file connector's source has
	 * `formatToConfirm: { proposed, named }` until the admin confirms or changes the format
	 * proposed from its path (`connectors.md` §1); `named` says whether the extension named one.
	 */
	source: null,
	/** The CSV delimiter: a source setting, never a template key (plan P13). */
	delimiter: '',
	/** `{ columns, records, more }` from `POST sample`, or null. */
	sample: null,
	/** Counts the times the data or how it is read changed: each asks for the sample once. */
	sampleAsk: 0,
	/** The saved template the draft started from: `{ id, name, revision, template, needsRemap }`. */
	base: null,
	/**
	 * The preset the draft starts from (design appendix §2.5): `{ id, label, variant, applied,
	 * unmatched, problem }`, or null. Map applies it (`applied`) when it opens with nothing mapped,
	 * and again, in place of its rows, when the post type changes; `unmatched` lists the roles it
	 * left without a field, `problem` why it couldn't apply.
	 */
	preset: null,
	/** A needs-remap template's open questions: `{ fields: [{key, type, mapping}], answers }`. */
	remap: null,
	/** The job option `publish` (posts): false writes drafts. */
	publish: true,
	/**
	 * The WordPress publish warning (`connectors.md` §2.18.5, D43) for a `wordpress` source:
	 * `inserted` is the filter the wizard inserted, while `source.filter` hasn't been edited since,
	 * else null; `dismissed`, whether the admin dismissed the warning for this template. Both are
	 * saved beside the template, never in it (`publishWarningOf`).
	 */
	publishGuard: { inserted: null, dismissed: false },
	/** The job option `minRecords` as typed (EmDash Task 30): empty for none. */
	minRecords: '',
	/** Save as template: `none`, `new` (with `name`), or `update` (the base). */
	save: { kind: 'none', name: '' },
	/**
	 * The Owner field as typed (EmDash's `ownerText`), or null when untouched. A valid one is written to
	 * `template.rules.owner` at once, and `ownerTyped` then keeps `draftOf` from deriving another.
	 */
	ownerText: null,
	ownerTyped: false,
	/** Where each row's mapping came from, by row id: `{ origin: 'name' | 'ai' | 'template' }`. */
	meta: {},
	suggestion: { status: 'idle', by: '' },
	dryRunJobId: null,
	/** The dry run as its last step answered, while `dryRunJobId` names it. */
	dryRun: null,
	runJobId: null,
	/** The real run as its last step answered. */
	run: null,
	generation: 0,
	dirty: false,
	/**
	 * The server's problems with the draft's `source.paging`, by key (`path`, `maxPages`, …; `''` for
	 * the paging itself or its kind), from a refused fetch (`pagingRefused`). Any draft change clears them.
	 */
	pagingProblems: {},
};

/**
 * The `source.paging` problems among a refusal's `data.problems` (`path: message`, or a message
 * that starts with its path), by key: `''` for the paging itself, its kind or a key it has no field for.
 *
 * @param {Array}    problems The refusal's problems.
 * @param {string[]} fields   The keys with a field of their own.
 * @return {Object} Messages by key; empty when none is about the paging.
 */
export function pagingProblemsOf( problems, fields ) {
	const out = {};
	for ( const problem of Array.isArray( problems ) ? problems : [] ) {
		const text = String( problem );
		const m = /^source\.paging(?:\.([A-Za-z]+))?(:?) (.*)$/.exec( text );
		if ( ! m ) {
			continue;
		}
		const key = fields.includes( m[ 1 ] ) ? m[ 1 ] : '';
		const message = ':' === m[ 2 ] ? m[ 3 ] : text;
		out[ key ] = out[ key ] ? `${ out[ key ] } ${ message }` : message;
	}
	return out;
}

/**
 * Whether a row is one of the template's top-level mappings: the Key, the Slug or the Published
 * date.
 *
 * @param {string} row The row id.
 * @return {boolean} Whether it is.
 */
const topLevel = ( row ) =>
	'key' === row || 'slug' === row || PUBLISHED_AT === row;

/**
 * The row ids a template maps: `key`, `slug`, `publishedAt`, `field:<name>`, `taxonomy:<name>`.
 *
 * @param {Object} template The draft.
 * @return {string[]} The row ids.
 */
export function mappedRows( template ) {
	const rows = [];
	if ( template.key ) {
		rows.push( 'key' );
	}
	if ( template.slug ) {
		rows.push( 'slug' );
	}
	if ( template.publishedAt ) {
		rows.push( PUBLISHED_AT );
	}
	for ( const name of Object.keys( template.fields ?? {} ) ) {
		rows.push( `field:${ name }` );
	}
	for ( const name of Object.keys( template.taxonomies ?? {} ) ) {
		rows.push( `taxonomy:${ name }` );
	}
	return rows;
}

/**
 * A row's mapping, or null.
 *
 * @param {Object} template The draft.
 * @param {string} row      The row id.
 * @return {?Object} The mapping.
 */
export function rowOf( template, row ) {
	if ( topLevel( row ) ) {
		return template[ row ] ?? null;
	}
	if ( row.startsWith( 'taxonomy:' ) ) {
		return template.taxonomies?.[ row.slice( 9 ) ] ?? null;
	}
	return template.fields?.[ row.slice( 6 ) ] ?? null;
}

/**
 * The draft with a row's mapping set, or removed when `mapping` is null.
 *
 * @param {Object}  template The draft.
 * @param {string}  row      The row id.
 * @param {?Object} mapping  The mapping.
 * @return {Object} The new draft.
 */
export function withRow( template, row, mapping ) {
	const next = { ...template };
	if ( topLevel( row ) ) {
		if ( null === mapping ) {
			delete next[ row ];
		} else {
			next[ row ] = mapping;
		}
		return next;
	}
	const [ group, name ] = row.startsWith( 'taxonomy:' )
		? [ 'taxonomies', row.slice( 9 ) ]
		: [ 'fields', row.slice( 6 ) ];
	const map = { ...( template[ group ] ?? {} ) };
	if ( null === mapping ) {
		delete map[ name ];
	} else {
		map[ name ] = mapping;
	}
	if ( 'taxonomies' === group && 0 === Object.keys( map ).length ) {
		delete next.taxonomies;
	} else {
		next[ group ] = map;
	}
	return next;
}

/**
 * Whether a sample key is an expression: in JSON and JSON Lines, a key holding a dot, which the
 * sample names in backticks (`` `No. of units` ``, the Source formats page), so a mapping reads it
 * with `expr`. A CSV or XLSX header is a column name as typed, backticks and all: read with `from`,
 * as in 1.0.0.
 *
 * @param {string} key    The sample key.
 * @param {string} format The source format.
 * @return {boolean} Whether it is.
 */
export const isExpressionKey = ( key, format ) =>
	[ 'json', 'jsonl' ].includes( format ) &&
	String( key ?? '' ).includes( '`' );

/**
 * The sample key a mapping reads: its `from`, or an `expr` that is one of the sample's quoted keys.
 * A hand-written expression reads no key.
 *
 * @param {?Object}  mapping The mapping.
 * @param {string[]} keys    The sample's keys.
 * @param {string}   format  The source format.
 * @return {string|undefined} The key.
 */
export function keyOf( mapping, keys, format ) {
	if ( mapping?.from ) {
		return mapping.from;
	}
	return isExpressionKey( mapping?.expr, format ) &&
		keys.includes( mapping.expr )
		? mapping.expr
		: undefined;
}

/**
 * A row's mapping for a source key: the key alone for Key and Slug, the key with the settings it has
 * for the Published date and taxonomies, otherwise the field's default type, or the type it already
 * has. A quoted JSON key is read with `expr`, any other with `from`.
 *
 * @param {Object}  template The draft.
 * @param {string}  row      The row id.
 * @param {string}  key      The source key.
 * @param {?Object} current  The row's mapping now.
 * @return {Object} The mapping.
 */
export function mappingFor( template, row, key, current = null ) {
	const source = isExpressionKey( key, template.source?.format )
		? { expr: key }
		: { from: key };
	if ( 'key' === row || 'slug' === row ) {
		return source;
	}
	if ( PUBLISHED_AT === row ) {
		// Its date settings stay with it: `format` and `tz`, never `output`.
		const { from, expr, ...settings } = current ?? {};
		return { ...settings, ...source };
	}
	if ( row.startsWith( 'taxonomy:' ) ) {
		const { from, expr, ...rest } = current ?? {};
		return { ...rest, ...source };
	}
	const entity = template.target?.entity ?? 'post';
	const type =
		current?.type && 'blocks' !== current.type
			? current.type
			: defaultType( entity, row.slice( 6 ) );
	const { from, expr, layout, ...settings } = current ?? {};
	return {
		...( current?.type === type ? settings : {} ),
		type,
		...source,
	};
}

/**
 * The draft with a new target: the fields the new entity can't write, the taxonomies of another
 * post type, and the Published date of a user or term (template-format.md §11.2), are dropped.
 *
 * @param {Object} template    The draft.
 * @param {Object} target      `{ entity, postType? , taxonomy? }`.
 * @param {Object} postTypesOf Post types by taxonomy name.
 * @return {Object} The new draft.
 */
export function withTarget( template, target, postTypesOf = {} ) {
	const next = { ...template, target };
	const fields = {};
	for ( const [ name, mapping ] of Object.entries( template.fields ?? {} ) ) {
		const core = Object.values( CORE ).some( ( list ) =>
			list.includes( name )
		);
		if ( ! core || CORE[ target.entity ].includes( name ) ) {
			fields[ name ] = mapping;
		}
	}
	next.fields = fields;
	if ( 'post' !== target.entity ) {
		delete next.taxonomies;
		delete next.publishedAt;
	} else if ( next.taxonomies ) {
		const kept = Object.fromEntries(
			Object.entries( next.taxonomies ).filter( ( [ name ] ) =>
				( postTypesOf[ name ] ?? [] ).includes( target.postType )
			)
		);
		if ( 0 === Object.keys( kept ).length ) {
			delete next.taxonomies;
		} else {
			next.taxonomies = kept;
		}
	}
	return next;
}

/**
 * EmDash's `deriveOwner`: from the template's name, else from the target.
 *
 * @param {?string} name   The template's name.
 * @param {?Object} target The target.
 * @return {string} The owner.
 */
export function deriveOwner( name, target ) {
	const fromName = ( name ?? '' )
		.toLowerCase()
		.replace( /[^a-z0-9]+/g, '-' )
		.slice( 0, OWNER_MAX )
		.replace( /^-+|-+$/g, '' );
	if ( '' !== fromName ) {
		return fromName;
	}
	let what = 'users';
	if ( 'post' === target?.entity ) {
		what = target.postType;
	} else if ( 'term' === target?.entity ) {
		what = target.taxonomy;
	}
	return `wizard-${ what ?? '' }`
		.replace( /[^A-Za-z0-9._:-]+/g, '-' )
		.slice( 0, OWNER_MAX )
		.replace( /^-+|-+$/g, '' );
}

/** `rules.updateFields`' longest list (`TemplateValidator::MAX_UPDATE_FIELDS`, EmDash `MAX_UPDATE_FIELDS`). */
export const MAX_UPDATE_FIELDS = 200;

/**
 * The names `rules.updateFields` can list (EmDash `mappingNamesOf`): each field, `slug`,
 * `publishedAt`, and `taxonomies.<name>`, in the order the template maps them; `bylines` when a
 * template from EmDash keeps it.
 *
 * @param {Object} template The draft.
 * @return {string[]} The names.
 */
export function mappingNames( template ) {
	return [
		...Object.keys( template.fields ?? {} ),
		...( template.slug ? [ 'slug' ] : [] ),
		...( template.publishedAt ? [ PUBLISHED_AT ] : [] ),
		...Object.keys( template.taxonomies ?? {} ).map(
			( name ) => `taxonomies.${ name }`
		),
		...( template.bylines ? [ 'bylines' ] : [] ),
	];
}

/**
 * The template the dry run runs: the draft, with `rules.owner` named (EmDash's `rulesOf` always
 * names it) from the template name being saved, the base's name, or the target, and
 * `rules.updateFields` left with the names the draft still maps (EmDash's `rulesOf` filters it
 * too), so a field unmapped after it was ticked never makes the template invalid.
 *
 * @param {Object} state The wizard's state.
 * @return {Object} The template.
 */
export function draftOf( state ) {
	const { template, save, base } = state;
	const typed = true === state.ownerTyped && Boolean( template.rules?.owner );
	const rules = { ...( template.rules ?? {} ) };
	if ( Array.isArray( rules.updateFields ) ) {
		const names = mappingNames( template );
		const listed = [ ...new Set( rules.updateFields ) ].filter( ( n ) =>
			names.includes( n )
		);
		if ( 0 === listed.length ) {
			delete rules.updateFields;
		} else {
			rules.updateFields = listed;
		}
	}
	// A copy saved as new finds its own missing entries, not the template's it came from.
	if ( typed ) {
		// An owner typed in Options is the owner, whatever the template is saved as (EmDash `ownerOf`).
	} else if ( 'new' === save.kind && base ) {
		rules.owner = deriveOwner( save.name, template.target );
	} else if ( ! rules.owner ) {
		rules.owner = deriveOwner(
			'new' === save.kind ? save.name : base?.name,
			template.target
		);
	}
	return { ...template, rules };
}

/**
 * The owner the dry run stamps (EmDash `ownerOf`): the one typed, else one derived from the
 * template's name or the target.
 *
 * @param {Object} state The wizard's state.
 * @return {string} The owner.
 */
export const ownerOf = ( state ) => draftOf( state ).rules.owner;

/**
 * Whether the draft differs from the saved template it started from.
 *
 * @param {Object} state The wizard's state.
 * @return {boolean} Whether it does.
 */
export function isEdited( state ) {
	if ( null === state.base ) {
		return true;
	}
	return (
		JSON.stringify( state.template ) !==
		JSON.stringify( state.base.template )
	);
}

/**
 * Why Next can't leave Map, or null (spec §4.6).
 *
 * @param {Object} state The wizard's state.
 * @param {Object} names Labels by taxonomy name.
 * @return {?string} The reason.
 */
export function mapBlocker( state, names = {} ) {
	const { template, remap } = state;
	const entity = template.target?.entity;
	if ( ! entity || false === remap?.targetAnswered ) {
		return __( 'Choose what each record becomes', 'flux-importer' );
	}
	if ( remap ) {
		const open = remap.fields.find( ( f ) => ! ( f.key in remap.answers ) );
		if ( open ) {
			return sprintf(
				/* translators: %s: a field name from another platform's template. */
				__( 'Choose a WordPress field for %s', 'flux-importer' ),
				open.key
			);
		}
		// Only a post target has taxonomies: for users and terms they are left out.
		const openTaxonomy = (
			'post' === entity ? remap.taxonomies ?? [] : []
		).find( ( t ) => ! ( t.name in remap.taxonomyAnswers ) );
		if ( openTaxonomy ) {
			return sprintf(
				/* translators: %s: a taxonomy name from another platform's template. */
				__( 'Choose a WordPress taxonomy for %s', 'flux-importer' ),
				openTaxonomy.name
			);
		}
	}
	if (
		! template.key ||
		( '' === ( template.key.from ?? '' ) &&
			'' === ( template.key.expr ?? '' ) )
	) {
		return __(
			'Choose the source key that identifies each record',
			'flux-importer'
		);
	}
	for ( const name of REQUIRED[ entity ] ?? [] ) {
		if ( ! template.fields?.[ name ] ) {
			return sprintf(
				/* translators: %s: a field's label. */
				__( '%s is required: map a source key to it', 'flux-importer' ),
				rowLabel( entity, `field:${ name }`, names )
			);
		}
	}
	for ( const [ name, mapping ] of Object.entries( template.fields ?? {} ) ) {
		const label = rowLabel( entity, `field:${ name }`, names );
		if ( 'portableText' === mapping.type && ! mapping.format ) {
			return sprintf(
				/* translators: %s: a field's label. */
				__(
					'%s is rich text: choose the format of its source',
					'flux-importer'
				),
				label
			);
		}
		if ( 'blocks' === mapping.type && ! mapping.layout?.pattern ) {
			return sprintf(
				/* translators: %s: a field's label. */
				__( '%s: choose a block layout', 'flux-importer' ),
				label
			);
		}
		if (
			'blocks' !== mapping.type &&
			'' === ( mapping.from ?? '' ) &&
			'' === ( mapping.expr ?? '' )
		) {
			return sprintf(
				/* translators: %s: a field's label. */
				__( '%s: enter an expression', 'flux-importer' ),
				label
			);
		}
	}
	if ( template.publishedAt && template.fields?.post_date ) {
		return __(
			'Published date and Date both write the post’s date: map only one of them',
			'flux-importer'
		);
	}
	if (
		template.publishedAt &&
		'' === ( template.publishedAt.from ?? '' ) &&
		'' === ( template.publishedAt.expr ?? '' )
	) {
		return sprintf(
			/* translators: %s: a field's label. */
			__( '%s: enter an expression', 'flux-importer' ),
			rowLabel( entity, PUBLISHED_AT )
		);
	}
	if ( 0 === Object.keys( template.fields ?? {} ).length ) {
		return __( 'Map at least one field', 'flux-importer' );
	}
	if ( 'new' === state.save.kind && '' === state.save.name.trim() ) {
		return __( 'Name the template to save it', 'flux-importer' );
	}
	if ( 'loading' === state.suggestion.status ) {
		return __( 'Wait for the suggestions to finish', 'flux-importer' );
	}
	if ( null !== state.ownerText && ! OWNER_PATTERN.test( state.ownerText ) ) {
		return __(
			'Use 1 to 100 letters, digits, dots, underscores, colons or hyphens for the owner',
			'flux-importer'
		);
	}
	return minRecordsProblem( state.minRecords ?? '' );
}

/** The largest `minRecords` (the runner's `MinRecords::MAX`, EmDash's `MIN_RECORDS_MAX`). */
export const MIN_RECORDS_MAX = 1000000;

/**
 * The job option `minRecords` from what was typed: a whole number from 1 to `MIN_RECORDS_MAX`,
 * or null when the field is empty or holds anything else.
 *
 * @param {string} text What was typed.
 * @return {?number} The minimum.
 */
export function minRecordsOf( text ) {
	const trimmed = text.trim();
	const n = /^\d+$/.test( trimmed ) ? Number( trimmed ) : 0;
	return n >= 1 && n <= MIN_RECORDS_MAX ? n : null;
}

/**
 * What is wrong with a typed `minRecords`, or null when it is empty or a minimum.
 *
 * @param {string} text What was typed.
 * @return {?string} The problem.
 */
export function minRecordsProblem( text ) {
	if ( '' === text.trim() || null !== minRecordsOf( text ) ) {
		return null;
	}
	return sprintf(
		/* translators: 1: the smallest number allowed, 2: the largest. */
		__( 'Enter a whole number from %1$s to %2$s.', 'flux-importer' ),
		formatNumber( 1 ),
		formatNumber( MIN_RECORDS_MAX )
	);
}

/**
 * The steps the step bar can go back to.
 *
 * @param {Object} state The wizard's state.
 * @return {Object} Whether each step is reached, by step.
 */
export function reachable( state ) {
	const ready = ( state.sample?.records?.length ?? 0 ) > 0;
	return {
		source: true,
		map: ready,
		preview: ready && null !== state.dryRunJobId,
		run: null !== state.runJobId,
	};
}

/**
 * The draft's paged fetch: its format, records path and paging, or null without paging.
 *
 * @param {Object} block The draft's `source` block.
 * @return {?Object} `{ format, records?, paging }`.
 */
export function pagedBlockOf( block ) {
	if ( ! block?.paging ) {
		return null;
	}
	return {
		format: block.format,
		...( undefined === block.records ? {} : { records: block.records } ),
		paging: block.paging,
	};
}

/**
 * The fetch a dry run needs first (WordPress Task 28, EmDash `pagedFetchFor`): the saved source
 * again, with the draft's `source` block, when it was last fetched here with another format,
 * records path or paging (the Source step fetches page 1 only). Null when its file already fits,
 * and for an upload.
 *
 * @param {Object} state The wizard's state.
 * @return {?{id: string, sourceBlock: Object}} The fetch.
 */
export function pagedFetchFor( state ) {
	const { source } = state;
	if (
		'saved' !== source?.kind ||
		JSON.stringify( pagedBlockOf( state.template.source ) ) ===
			JSON.stringify( source.paged ?? null )
	) {
		return null;
	}
	return { id: source.id, sourceBlock: state.template.source };
}

/** Actions that leave the draft as it is; every other one discards the dry run. */
const KEEPS_DRAFT = new Set( [
	'presetRefused',
	'publishWarningDismissed',
	'templateRevised',
	'sourceFetched',
	'formatConfirmed',
	'pagingRefused',
	'stepChanged',
	'advanced',
	'sampleRead',
	'suggestionStarted',
	'suggestionFinished',
	'templateSaved',
	'dryRunStarted',
	'dryRunStepped',
	'runStarted',
	'runStepped',
	'templatesRead',
] );

/**
 * A source without its format to confirm.
 *
 * @param {Object} source The wizard's source.
 * @return {Object} The source.
 */
function withoutConfirm( source ) {
	const { formatToConfirm, ...rest } = source; // eslint-disable-line no-unused-vars
	return rest;
}

function changed( state, next ) {
	return {
		...next,
		dryRunJobId: null,
		dryRun: null,
		generation: state.generation + 1,
		dirty: true,
		pagingProblems: {},
	};
}

/**
 * The remap questions of a template that waits for them (Ruling 23): its fields whose key is no
 * WordPress target are taken out of the draft until each gets one.
 *
 * @param {Object} template The saved template.
 * @param {Object} needs    The server's `remap`.
 * @return {{template: Object, remap: ?Object}} The draft and the questions.
 */
function openRemap( template, needs ) {
	if ( ! needs ) {
		return { template, remap: null };
	}
	const fields = { ...( template.fields ?? {} ) };
	const asked = [];
	for ( const field of needs.fields ?? [] ) {
		asked.push( { ...field, mapping: fields[ field.key ] } );
		delete fields[ field.key ];
	}
	const taxonomies = { ...( template.taxonomies ?? {} ) };
	const askedTaxonomies = [];
	for ( const name of needs.taxonomies ?? [] ) {
		askedTaxonomies.push( { name, mapping: taxonomies[ name ] } );
		delete taxonomies[ name ];
	}
	const draft = { ...template, fields };
	if ( 0 === Object.keys( taxonomies ).length ) {
		delete draft.taxonomies;
	} else {
		draft.taxonomies = taxonomies;
	}
	if ( needs.target || ! draft.target ) {
		draft.target = { entity: 'post', postType: 'post' };
	}
	return {
		template: draft,
		remap: {
			// The other platform's target means nothing here: Import as is asked first.
			targetAnswered: ! needs.target,
			fields: asked,
			taxonomies: askedTaxonomies,
			answers: {},
			taxonomyAnswers: {},
		},
	};
}

/**
 * Whether two mappings are the same.
 *
 * @param {?Object} a A mapping.
 * @param {?Object} b Another.
 * @return {boolean} Whether they are.
 */
const same = ( a, b ) => JSON.stringify( a ) === JSON.stringify( b );

/**
 * A remap answer moved: the row it filled is emptied only while it still holds the asked
 * mapping (the table may have changed it since), and the new row is the user's.
 *
 * @param {Object}  state  The wizard's state.
 * @param {string}  prefix `field` or `taxonomy`.
 * @param {?string} before The row answered before, or empty.
 * @param {string}  target The row answered now, or '' to leave it out.
 * @param {Object}  asked  The asked mapping.
 * @return {{template: Object, meta: Object}} The draft and the rows' origins.
 */
function moveAnswer( state, prefix, before, target, asked ) {
	let template = state.template;
	const meta = { ...state.meta };
	if (
		before &&
		same( rowOf( template, `${ prefix }:${ before }` ), asked )
	) {
		template = withRow( template, `${ prefix }:${ before }`, null );
		delete meta[ `${ prefix }:${ before }` ];
	}
	if ( target ) {
		template = withRow( template, `${ prefix }:${ target }`, asked );
		meta[ `${ prefix }:${ target }` ] = { origin: 'user' };
	}
	return { template, meta };
}

/**
 * The draft with a remap question answered: the field's mapping moves to `target`, or leaves the
 * template when `target` is ''; `rules.updateFields` follows it.
 *
 * @param {Object} state  The wizard's state.
 * @param {string} key    The other platform's field.
 * @param {string} target The WordPress field, or '' to leave it out.
 * @return {Object} The new draft, the rows' origins and the questions.
 */
function answerRemap( state, key, target ) {
	const { remap } = state;
	const field = remap.fields.find( ( f ) => f.key === key );
	const before = remap.answers[ key ];
	const moved = moveAnswer( state, 'field', before, target, field.mapping );
	const { meta } = moved;
	let { template } = moved;
	const updates = template.rules?.updateFields;
	if ( Array.isArray( updates ) ) {
		const renamed = updates
			.map( ( name ) =>
				name === key || ( before && name === before ) ? target : name
			)
			.filter( Boolean );
		template = {
			...template,
			rules: { ...template.rules, updateFields: renamed },
		};
	}
	return {
		template,
		meta,
		remap: { ...remap, answers: { ...remap.answers, [ key ]: target } },
	};
}

/**
 * The questions after Import as changed: answered, and the answers the new target can't write
 * (another entity's fields, another post type's taxonomies) are asked again.
 *
 * @param {?Object} remap    The questions.
 * @param {Object}  template The draft with the new target.
 * @return {?Object} The questions.
 */
function remapForTarget( remap, template ) {
	if ( ! remap ) {
		return null;
	}
	const entity = template.target.entity;
	const answers = Object.fromEntries(
		Object.entries( remap.answers ).filter(
			( [ , name ] ) =>
				'' === name ||
				name.startsWith( 'meta:' ) ||
				( CORE[ entity ] ?? [] ).includes( name )
		)
	);
	const taxonomyAnswers = Object.fromEntries(
		Object.entries( remap.taxonomyAnswers ?? {} ).filter(
			( [ , name ] ) =>
				'' === name || undefined !== template.taxonomies?.[ name ]
		)
	);
	return { ...remap, targetAnswered: true, answers, taxonomyAnswers };
}

/** A fresh publish warning: no filter inserted, not dismissed. */
const NO_GUARD = { inserted: null, dismissed: false };

/**
 * Whether the run will be of a saved template: one being saved now, or the base unchanged.
 *
 * @param {Object} state The wizard's state.
 * @return {boolean} Whether it will.
 */
export function runsSaved( state ) {
	if ( 'new' === state.save.kind ) {
		return true;
	}
	if ( null === state.base ) {
		return false;
	}
	return (
		null !== state.remap ||
		'update' === state.save.kind ||
		! isEdited( state )
	);
}

/**
 * The guard of the saved source the data comes from (`connectors.md` §2.18.5, D43, D50, D72): by
 * its kind and guard key (Flux Importer Pro's WordPress, Shopify or WooCommerce source, or a source
 * set to read drafts), or null.
 *
 * @param {Object} state The wizard's state.
 * @return {?{filter: ?string, warning: string, note: ?string}} The guard.
 */
export const sourceGuardOf = ( state ) =>
	'saved' === state.source?.kind
		? guardOf( state.source?.sourceKind, state.source?.sourceResource )
		: null;

/**
 * Whether the data comes from a saved source whose resource has a guard, so its jobs carry the
 * publish warning, and goes into posts.
 *
 * @param {Object} state The wizard's state.
 * @return {boolean} Whether it does.
 */
export const fromWordPress = ( state ) =>
	null !== sourceGuardOf( state ) && 'post' === state.template.target?.entity;

/**
 * The filter the wizard offers for the source's kind and resource, or null.
 *
 * @param {Object} state The wizard's state.
 * @return {?string} The filter.
 */
export const guardFilterOf = ( state ) =>
	sourceGuardOf( state )?.filter ?? null;

/**
 * Whether the job publishes posts (`connectors.md` §2.18.5, on WordPress): `publishes()` over the
 * draft and the job option.
 *
 * @param {Object} state The wizard's state.
 * @return {boolean} Whether it does.
 */
export const publishesPosts = ( state ) =>
	publishes( {
		entity: state.template.target?.entity,
		status: state.template.fields?.post_status,
		publish: state.publish,
		publishAt: Boolean( state.template.publishAt ),
	} );

/**
 * Whether the filter the wizard inserted is still the template's, unedited, and carries this
 * source's guard (`carries()`): a filter inserted for another resource doesn't count, and a guard
 * without a filter (a draft mode's) is never inserted.
 *
 * @param {Object} state The wizard's state.
 * @return {boolean} Whether it is.
 */
export const filterInserted = ( state ) =>
	null !== guardFilterOf( state ) &&
	null !== state.publishGuard.inserted &&
	state.template.source?.filter === state.publishGuard.inserted &&
	carries( state.publishGuard.inserted, guardFilterOf( state ) );

/**
 * Whether the draft carries the guard the wizard offers (`guarded()`): the filter it inserted,
 * unedited, and `rules.missing: { action: "unpublish" }`, in a template the run saves (a one-off
 * run finds nothing missing).
 *
 * @param {Object} state The wizard's state.
 * @return {boolean} Whether it does.
 */
export const publishGuarded = ( state ) =>
	guarded( {
		filterInserted: filterInserted( state ),
		missingAction: state.template.rules?.missing?.action ?? null,
		runsMissing: runsSaved( state ),
	} );

/**
 * Whether the publish warning shows (`connectors.md` §2.18.5, D50): a guarded source's job
 * publishes, without its guard, and the admin hasn't dismissed it for this template.
 *
 * @param {Object} state The wizard's state.
 * @return {boolean} Whether it does.
 */
export const publishWarningShown = ( state ) =>
	fromWordPress( state ) &&
	publishesPosts( state ) &&
	! publishGuarded( state ) &&
	! state.publishGuard.dismissed;

/**
 * What a template save sends beside the template (`TemplatesEndpoint`, `publishWarning`), for a
 * `wordpress` source; undefined for any other.
 *
 * @param {Object} state The wizard's state.
 * @return {Object|undefined} `{ insertedFilter, dismissed }`.
 */
export function publishWarningOf( state ) {
	if ( ! fromWordPress( state ) ) {
		return undefined;
	}
	return {
		insertedFilter: filterInserted( state )
			? state.publishGuard.inserted
			: null,
		dismissed: state.publishGuard.dismissed,
	};
}

/**
 * The wizard's reducer.
 *
 * @param {Object} state  The state.
 * @param {Object} action The action.
 * @return {Object} The next state.
 */
export function reducer( state, action ) {
	const next = apply( state, action );
	if ( next === state || KEEPS_DRAFT.has( action.type ) ) {
		return next;
	}
	return changed( state, next );
}

function apply( state, action ) {
	switch ( action.type ) {
		case 'stepChanged':
			// The step bar and Back: only to a step already reached.
			return reachable( state )[ action.step ]
				? { ...state, step: action.step }
				: state;
		case 'advanced':
			// Next, once the step it leaves has nothing blocking it.
			return { ...state, step: action.step };
		case 'sourceReady':
			return {
				...state,
				source: action.source,
				// Other data: a preset chosen for the last data is chosen again for this one.
				preset: null,
				publishGuard: NO_GUARD,
				delimiter: action.delimiter ?? '',
				template: { ...state.template, source: action.sourceBlock },
				sample: null,
				sampleAsk: state.sampleAsk + 1,
				suggestion: { status: 'idle', by: '' },
			};
		case 'sourceBlockChanged':
			return {
				...state,
				// The inserted filter lapses once the filter is edited (`connectors.md` §2.18.5).
				publishGuard:
					action.sourceBlock.filter === state.template.source?.filter
						? state.publishGuard
						: { ...state.publishGuard, inserted: null },
				// Choosing another format confirms it as much as Confirm does.
				source:
					state.source?.formatToConfirm &&
					action.sourceBlock.format !== state.template.source.format
						? withoutConfirm( state.source )
						: state.source,
				template: { ...state.template, source: action.sourceBlock },
				delimiter: action.delimiter ?? state.delimiter,
				sample: null,
				sampleAsk: state.sampleAsk + 1,
			};
		case 'pagingChanged': {
			// Paging changes what the import fetches, not page 1, which is what was sampled.
			const { paging, ...rest } = state.template.source;
			return {
				...state,
				template: {
					...state.template,
					source: action.paging
						? { ...rest, paging: action.paging }
						: rest,
				},
			};
		}
		case 'pagingRefused':
			// The fetch refused the paging (review I1): back to Source, where its fields show why.
			return {
				...state,
				pagingProblems: action.problems,
				step: 'source',
			};
		case 'formatConfirmed':
			return state.source?.formatToConfirm
				? { ...state, source: withoutConfirm( state.source ) }
				: state;
		case 'sourceFetched': {
			if ( 'saved' !== state.source?.kind ) {
				return state;
			}
			const { paged, ...source } = state.source;
			return {
				...state,
				source: {
					...source,
					bytes: action.bytes,
					...( action.paged ? { paged: action.paged } : {} ),
				},
			};
		}
		case 'sampleRead':
			return { ...state, sample: action.sample };
		case 'templateLoaded': {
			// A saved template replaces a preset chosen before it.
			const { template, remap } = openRemap(
				action.base.template,
				action.base.needsRemap ? action.base.remap : null
			);
			const meta = Object.fromEntries(
				mappedRows( template ).map( ( row ) => [
					row,
					{ origin: 'template' },
				] )
			);
			return {
				...state,
				// The template says its format, so there is nothing left to confirm.
				source: state.source?.formatToConfirm
					? withoutConfirm( state.source )
					: state.source,
				base: action.base,
				preset: null,
				publishGuard: {
					inserted:
						true === action.base.publishWarning?.filterInserted
							? action.base.template.source?.filter ?? null
							: null,
					dismissed: true === action.base.publishWarning?.dismissed,
				},
				template: {
					...template,
					// The data chosen on Source is read with the template's own settings.
					source: action.base.template.source ?? { format: 'csv' },
				},
				remap,
				meta,
				save: { kind: 'none', name: '' },
				ownerText: null,
				ownerTyped: false,
				suggestion: { status: 'done', by: 'template' },
				sample: null,
				sampleAsk: state.sampleAsk + 1,
				step: remap ? 'map' : state.step,
			};
		}
		case 'presetChosen':
			// A preset starts the draft afresh: its variant says how to read the data.
			return {
				...state,
				source: state.source?.formatToConfirm
					? withoutConfirm( state.source )
					: state.source,
				preset: {
					id: action.preset.id,
					label: action.preset.label,
					variant: action.variant,
					applied: false,
					unmatched: [],
					problem: null,
				},
				base: null,
				remap: null,
				publishGuard: NO_GUARD,
				template: {
					version: 1,
					source: action.sourceBlock,
					target: state.template.target,
					fields: {},
				},
				meta: {},
				save: { kind: 'none', name: '' },
				ownerText: null,
				ownerTyped: false,
				suggestion: { status: 'idle', by: '' },
				sample: null,
				sampleAsk: state.sampleAsk + 1,
			};
		case 'presetApplied': {
			// An answer for a post type the admin has since left is stale: the new one is asked.
			if (
				action.template?.target?.postType !==
					state.template.target?.postType ||
				null === state.preset ||
				state.preset.applied
			) {
				return state;
			}
			const template = {
				...action.template,
				// The data is read as Source reads it now, into the post type Map shows now.
				source: state.template.source,
				target: state.template.target,
			};
			if ( state.template.rules ) {
				// Rules set on Map before a post type change stay over the preset's.
				template.rules = {
					...action.template.rules,
					...state.template.rules,
				};
			}
			return {
				...state,
				template,
				meta: Object.fromEntries(
					mappedRows( template ).map( ( row ) => [
						row,
						{ origin: 'preset' },
					] )
				),
				preset: {
					...state.preset,
					applied: true,
					unmatched: action.unmatched ?? [],
				},
				suggestion: { status: 'done', by: 'preset' },
			};
		}
		case 'presetRefused':
			// Map goes on as it would without a preset: suggestions, then the admin's choices.
			return {
				...state,
				preset: {
					...state.preset,
					applied: true,
					problem: action.problem,
				},
			};
		case 'targetChanged': {
			if ( presetResets( state, action.target ) ) {
				// What a preset maps depends on the post type (design appendix §2.4): the rows go, as
				// EmDash clears the fields on a collection change, and Map applies it again on the
				// next post type. The rules set on Map stay.
				return {
					...state,
					template: {
						version: 1,
						source: state.template.source,
						target: action.target,
						fields: {},
						...( state.template.rules
							? { rules: state.template.rules }
							: {} ),
					},
					meta: {},
					preset: {
						...state.preset,
						applied: false,
						unmatched: [],
					},
					suggestion: { status: 'idle', by: '' },
				};
			}
			const template = withTarget(
				state.template,
				action.target,
				action.postTypesOf
			);
			return {
				...state,
				template,
				remap: remapForTarget( state.remap, template ),
				// A template being re-mapped keeps its own mapping: nothing is suggested over it.
				suggestion: state.remap
					? state.suggestion
					: { status: 'idle', by: '' },
			};
		}
		case 'rowSet':
			return {
				...state,
				template: withRow( state.template, action.row, action.mapping ),
				meta: {
					...state.meta,
					[ action.row ]: { origin: action.origin ?? 'user' },
				},
			};
		case 'rowCleared': {
			const meta = { ...state.meta };
			delete meta[ action.row ];
			return {
				...state,
				template: withRow( state.template, action.row, null ),
				meta,
			};
		}
		case 'rowsSuggested': {
			let template = state.template;
			const meta = { ...state.meta };
			for ( const [ row, mapping, origin ] of action.rows ) {
				if (
					action.replace ||
					null === rowOf( template, row ) ||
					'user' !== meta[ row ]?.origin
				) {
					template = withRow( template, row, mapping );
					if ( null === mapping ) {
						delete meta[ row ];
					} else {
						meta[ row ] = { origin };
					}
				}
			}
			return {
				...state,
				template,
				meta,
				suggestion: {
					status: 'done',
					by: action.by,
					warnings: action.warnings ?? [],
				},
			};
		}
		case 'suggestionStarted':
			return { ...state, suggestion: { status: 'loading', by: '' } };
		case 'suggestionFinished':
			return {
				...state,
				suggestion: {
					status: 'done',
					by: action.by,
					warnings: action.warnings ?? [],
				},
			};
		case 'remapAnswered':
			return {
				...state,
				...answerRemap( state, action.key, action.target ),
			};
		case 'remapTaxonomyAnswered': {
			const { remap } = state;
			const asked = remap.taxonomies.find(
				( t ) => t.name === action.name
			);
			const { template, meta } = moveAnswer(
				state,
				'taxonomy',
				remap.taxonomyAnswers[ action.name ],
				action.target,
				asked.mapping
			);
			return {
				...state,
				template,
				meta,
				remap: {
					...remap,
					taxonomyAnswers: {
						...remap.taxonomyAnswers,
						[ action.name ]: action.target,
					},
				},
			};
		}
		case 'ownerTyped': {
			// Null is no owner again, on a saved template that sets none (EmDash `changeOwner`).
			const text = action.text;
			const rules = { ...( state.template.rules ?? {} ) };
			let typed = state.ownerTyped;
			if ( null === text ) {
				delete rules.owner;
				typed = false;
			} else if ( OWNER_PATTERN.test( text ) ) {
				rules.owner = text;
				typed = true;
			}
			const template = { ...state.template, rules };
			if ( 0 === Object.keys( rules ).length ) {
				delete template.rules;
			}
			return { ...state, template, ownerText: text, ownerTyped: typed };
		}
		case 'rulesChanged': {
			const rules = {
				...( state.template.rules ?? {} ),
				...action.patch,
			};
			for ( const [ k, v ] of Object.entries( rules ) ) {
				if ( undefined === v || null === v || false === v ) {
					delete rules[ k ];
				}
			}
			return { ...state, template: { ...state.template, rules } };
		}
		case 'childrenChanged': {
			// Child records (`template-format.md` §13): the maps as Map's Child records section left them.
			const template = { ...state.template, children: action.children };
			if ( undefined === action.children ) {
				delete template.children;
			}
			return { ...state, template };
		}
		case 'publishGuardInserted': {
			// The filter and the unpublish rule (`connectors.md` §2.18.5), recorded as inserted. A
			// filter already there is kept, combined with the guard; a guard inserted for another
			// resource, still unedited, is replaced (combined, it could match nothing).
			const guard = guardFilterOf( state );
			if ( null === guard ) {
				return state;
			}
			const current = state.template.source?.filter;
			const stale =
				null !== state.publishGuard.inserted &&
				current === state.publishGuard.inserted &&
				! carries( current, guard );
			const filter = guardedFilter(
				stale ? withoutGuard( current ) : current,
				guard
			);
			const rules = state.template.rules ?? {};
			return {
				...state,
				template: {
					...state.template,
					source: {
						...state.template.source,
						filter,
					},
					rules: {
						...rules,
						missing: {
							action: 'unpublish',
							maxPercent: rules.missing?.maxPercent ?? 25,
						},
					},
				},
				publishGuard: {
					...state.publishGuard,
					inserted: filter,
				},
			};
		}
		case 'publishWarningDismissed':
			return {
				...state,
				publishGuard: { ...state.publishGuard, dismissed: true },
			};
		case 'templateRevised':
			// The saved template's new revision (a dismissal saved alone); the draft stays as it is.
			return null !== state.base && state.base.id === action.base.id
				? { ...state, base: action.base }
				: state;
		case 'publishChanged':
			return state.publish === action.publish
				? state
				: { ...state, publish: action.publish };
		case 'minRecordsChanged':
			return state.minRecords === action.minRecords
				? state
				: { ...state, minRecords: action.minRecords };
		case 'saveChanged':
			return { ...state, save: action.save };
		case 'templateSaved':
			return {
				...state,
				base: action.base,
				template: action.base.template,
				remap: null,
				save: { kind: 'none', name: '' },
				ownerText: null,
				ownerTyped: false,
			};
		case 'dryRunStarted':
			return action.generation === state.generation
				? { ...state, dryRunJobId: action.job.id, dryRun: action.job }
				: state;
		case 'dryRunStepped':
			return action.job.id === state.dryRunJobId
				? { ...state, dryRun: action.job }
				: state;
		case 'runStarted':
			return {
				...state,
				runJobId: action.job.id,
				run: action.job,
				step: 'run',
			};
		case 'runStepped':
			return action.job.id === state.runJobId
				? { ...state, run: action.job }
				: state;
		default:
			return state;
	}
}

/**
 * Whether a new target clears the draft for the chosen preset to be applied again (design appendix
 * §2.4): a preset is chosen and not refused, and the entity or post type changes. Every change
 * clears, so going to Users and back to a post type applies the preset again.
 *
 * @param {Object} state  The wizard's state.
 * @param {Object} target The new target.
 * @return {boolean} Whether it does.
 */
export function presetResets( state, target ) {
	const before = state.template.target;
	return (
		null !== state.preset &&
		null === state.preset.problem &&
		( before?.entity !== target.entity ||
			before?.postType !== target.postType ||
			before?.taxonomy !== target.taxonomy )
	);
}

/**
 * Whether Map is to apply the chosen preset (design appendix §2.5): one is chosen and not yet
 * applied, the draft maps nothing, and it imports posts. Suggestions wait while it does.
 *
 * @param {Object} state The wizard's state.
 * @return {boolean} Whether it is.
 */
export function presetPending( state ) {
	return (
		null !== state.preset &&
		! state.preset.applied &&
		'post' === state.template.target?.entity &&
		0 === mappedRows( state.template ).length
	);
}

/**
 * Whether the action changes the draft, for a caller that wants to know before dispatching.
 *
 * @param {Object} action The action.
 * @return {boolean} Whether it does.
 */
export const changesDraft = ( action ) => ! KEEPS_DRAFT.has( action.type );
