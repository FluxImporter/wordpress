import { __ } from '@wordpress/i18n';
import { isUrlKind } from '../../home/sources/display.js';

/** The extensions the wizard takes, by format (spec §3). */
const EXTENSIONS = {
	csv: 'csv',
	json: 'json',
	jsonl: 'jsonl',
	ndjson: 'jsonl',
	xml: 'xml',
	xlsx: 'xlsx',
};

/** What the file picker offers. */
export const ACCEPT = '.csv,.json,.jsonl,.ndjson,.xml,.xlsx';

/**
 * The format a file name or address names, or null.
 *
 * @param {string} name A file name or a URL.
 * @return {?string} `csv`, `json`, `jsonl`, `xml` or `xlsx`.
 */
export function formatOf( name ) {
	let path = String( name ?? '' );
	try {
		path = new URL( path ).pathname;
	} catch {
		// A file name, not a URL.
	}
	const match = /\.([a-z0-9]+)$/i.exec( path );
	return match ? EXTENSIONS[ match[ 1 ].toLowerCase() ] ?? null : null;
}

/**
 * The media types that name a format (docs/shared/connectors.md §1; Flux Relay serves
 * `application/jsonl`, §8.4). Not `application/json-seq`: its records start with RS (0x1E),
 * which the JSON Lines reader doesn't strip.
 */
const TYPES = {
	'text/csv': 'csv',
	'application/csv': 'csv',
	'application/json': 'json',
	'application/jsonl': 'jsonl',
	'application/jsonlines': 'jsonl',
	'application/x-jsonlines': 'jsonl',
	'application/x-ndjson': 'jsonl',
	'application/xml': 'xml',
	'text/xml': 'xml',
	'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet': 'xlsx',
};

/**
 * The format a server's media type names (a URL source's last fetch's `contentType`), or null.
 * `+json` and `+xml` types (`application/feed+json`, `application/rss+xml`) are JSON and XML.
 *
 * @param {?string} type The media type, lower-case and without parameters.
 * @return {?string} `csv`, `json`, `jsonl`, `xml` or `xlsx`.
 */
export function formatOfType( type ) {
	const t = String( type ?? '' );
	if ( Object.hasOwn( TYPES, t ) ) {
		return TYPES[ t ];
	}
	if ( t.endsWith( '+json' ) ) {
		return 'json';
	}
	return t.endsWith( '+xml' ) ? 'xml' : null;
}

/**
 * The SQL kinds (`connectors.md` §1): a query's rows, always written as JSON Lines.
 */
const SQL_KINDS = [ 'sqlserver', 'mysql', 'postgres' ];

/**
 * The format a saved source is read in, and whether the admin must confirm it (`connectors.md`
 * §1, §2.8): the format its provider's form names, before every other rule (an API connector's
 * records are JSON Lines); a URL source's from its address, else from the media type its server
 * named (Flux Relay's `application/jsonl`); a SQL kind's output (SQL Server, MySQL and MariaDB,
 * PostgreSQL) is always JSON Lines, also from a Pro plugin whose form names no format; a file
 * connector's proposed from its path's extension (CSV when it names none), for the admin to
 * confirm.
 *
 * @param {Object}    source  The source row.
 * @param {Object}    [last]  The fetch just made (`sources/fetch`), else the row's `lastFetch`.
 * @param {?Object[]} [kinds] The kinds with their forms (`sources/kinds`), when known.
 * @return {{format: string, confirm: boolean}} The format.
 */
export function formatOfSource( source, last, kinds = null ) {
	const named = isUrlKind( source.kind )
		? null
		: ( kinds ?? [] ).find( ( k ) => k.kind === source.kind )?.form?.format;
	if ( Object.values( EXTENSIONS ).includes( named ) ) {
		return { format: named, confirm: false };
	}
	if ( isUrlKind( source.kind ) ) {
		return {
			format:
				formatOf( source.url ) ??
				formatOfType(
					last?.contentType ?? source.lastFetch?.contentType
				) ??
				'csv',
			confirm: false,
		};
	}
	if ( SQL_KINDS.includes( source.kind ) ) {
		return { format: 'jsonl', confirm: false };
	}
	const path = source.config?.path;
	return {
		format: ( 'string' === typeof path ? formatOf( path ) : null ) ?? 'csv',
		confirm: true,
	};
}

/** The formats, in words, for the Format select. */
export const formatOptions = () => [
	{ value: 'csv', label: __( 'CSV', 'flux-importer' ) },
	{ value: 'json', label: __( 'JSON', 'flux-importer' ) },
	{ value: 'jsonl', label: __( 'JSON Lines', 'flux-importer' ) },
	{ value: 'xml', label: __( 'XML', 'flux-importer' ) },
	{ value: 'xlsx', label: __( 'XLSX', 'flux-importer' ) },
];

/** An XML element name (`SourcePaths::XML_NAME`, without the Unicode classes PCRE gives it). */
const XML_NAME = /^[\p{L}_:][\p{L}\p{M}\p{N}._:·-]*$/u;

/**
 * The XML records path from what was typed: element names from the root, as an XPath
 * (`/feed/item`) or as the reader writes it (`feed/item`). Any other XPath is null (spec §3).
 *
 * @param {string} typed The text typed.
 * @return {?string} The reader's path, or null.
 */
export function xmlRecordsPath( typed ) {
	const path = typed.trim().replace( /^\//, '' );
	if ( '' === path ) {
		return '';
	}
	const parts = path.split( '/' );
	return parts.every( ( part ) => XML_NAME.test( part ) ) ? path : null;
}

/** The CSV delimiters, in words. */
export const delimiterOptions = () => [
	{ value: '', label: __( 'Comma', 'flux-importer' ) },
	{ value: ';', label: __( 'Semicolon', 'flux-importer' ) },
	{ value: '\t', label: __( 'Tab', 'flux-importer' ) },
	{ value: '|', label: __( 'Pipe', 'flux-importer' ) },
];
