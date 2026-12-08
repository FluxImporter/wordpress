import { __, sprintf } from '@wordpress/i18n';

/** The built-in URL source's kind. A row without `kind` is a URL source. */
export const URL_KIND = 'url';

/**
 * Whether a row is a URL source (EmDash `isUrlKind`, `admin/home/sources/display.ts`).
 *
 * @param {string|undefined} kind The row's kind.
 * @return {boolean} Whether it is the URL kind.
 */
export const isUrlKind = ( kind ) => undefined === kind || URL_KIND === kind;

/**
 * The credential names a source uses: a URL source's `credential`, or the names a provider's
 * source keeps in `config.credentials` (secret name to credential name).
 *
 * @param {Object} row The source.
 * @return {string[]} The names.
 */
export function credentialsOf( row ) {
	if ( 'string' === typeof row?.credential ) {
		return [ row.credential ];
	}
	const map = row?.config?.credentials;
	if ( null === map || 'object' !== typeof map || Array.isArray( map ) ) {
		return [];
	}
	return Object.values( map ).filter( ( name ) => 'string' === typeof name );
}

/**
 * A kind's entry in `sources/kinds`, or undefined when no provider has it.
 *
 * @param {string}        kind  The kind.
 * @param {Object[]|null} kinds `sources/kinds`, or null while unknown.
 * @return {Object|undefined} `{kind, label, form}`.
 */
export const kindInfo = ( kind, kinds ) =>
	( kinds ?? [] ).find( ( k ) => k.kind === kind );

/**
 * A kind as the admin names it: its form's label, else the kind itself (EmDash `kindLabel`).
 *
 * @param {string}        kind  The kind.
 * @param {Object[]|null} kinds `sources/kinds`.
 * @return {string} The label.
 */
export const kindLabel = ( kind, kinds ) =>
	kindInfo( kind, kinds )?.form?.label ?? kind;

/**
 * Whether a provider's source can't be used: `sources/kinds` loaded and no provider has its kind
 * (the plugin that added it was deactivated). Unknown while the kinds are not loaded.
 *
 * @param {Object}        row   The source.
 * @param {Object[]|null} kinds `sources/kinds`, or null while unknown.
 * @return {boolean} Whether it is unavailable.
 */
export const isUnavailable = ( row, kinds ) =>
	! isUrlKind( row.kind ) &&
	Array.isArray( kinds ) &&
	undefined === kindInfo( row.kind, kinds );

/**
 * A source's address as the lists show it (EmDash `urlLabel`): host and path only. The userinfo
 * and the query may hold a secret. Text that is not a URL gives "".
 *
 * @param {string} url The address.
 * @return {string} The label.
 */
export function urlLabel( url ) {
	try {
		const parsed = new URL( url );
		return `${ parsed.host }${ parsed.pathname }`;
	} catch {
		return '';
	}
}

/**
 * Where a source reads from: a URL's host and path; a provider's kind and host (EmDash
 * `kindAndHost`, "{kind} · {host}"), then a file connector's path.
 *
 * @param {Object}        row   The source.
 * @param {Object[]|null} kinds `sources/kinds`.
 * @return {string} The words.
 */
export function whereOf( row, kinds ) {
	if ( isUrlKind( row.kind ) ) {
		return urlLabel( row.url ?? '' );
	}
	const kind = kindLabel( row.kind, kinds );
	const host = 'string' === typeof row.config?.host ? row.config.host : '';
	const path = 'string' === typeof row.config?.path ? row.config.path : '';
	const parts = [ kind, host, path ].filter( ( p ) => '' !== p );
	return parts.join(
		/* translators: Between a source's kind, host and path ("FTP · files.example.com"). */
		__( ' · ', 'flux-importer' )
	);
}

/**
 * Why a source can't be used while its kind has no provider.
 *
 * @param {Object} row The source.
 * @return {string} The sentence.
 */
export const unavailableText = ( row ) =>
	sprintf(
		/* translators: %s: a source kind such as ftp. */
		__(
			'Unavailable: no active plugin reads “%s” sources. Activate the plugin that added it to use this source.',
			'flux-importer'
		),
		row.kind
	);
