import { SelectControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { useWizard } from '../context.js';
import { pagingProblemsOf } from '../state.js';
import { CommitField } from './HowToRead.jsx';
import { Problem } from './tabs.jsx';

/** The paging keys with a field of their own; the server's problems with others show above them. */
const FIELDS = [ 'path', 'param', 'start', 'size', 'sizeParam', 'maxPages' ];

/** `source.paging.maxPages`: at most, and when empty (`template-format.md` §10). */
export const PAGING_MAX_PAGES = 1000;
export const PAGING_DEFAULT_PAGES = 100;
/** `source.paging.size`: at most. */
export const PAGING_MAX_SIZE = 10000;

/**
 * The kinds a format can use: a next URL is read from a JSON document (EmDash Ruling 33).
 *
 * @param {string} format The source block's format.
 * @return {string[]} The kinds, `none` first.
 */
const kindsFor = ( format ) =>
	[ 'none', 'link', 'next', 'page', 'offset' ].filter(
		( k ) => 'jsonl' !== format || 'next' !== k
	);

const kindLabels = () => ( {
	none: __( 'No paging: one request', 'flux-importer' ),
	link: __( 'From the Link header', 'flux-importer' ),
	next: __( 'A next URL in the response', 'flux-importer' ),
	page: __( 'A page number', 'flux-importer' ),
	offset: __( 'An offset', 'flux-importer' ),
} );

/**
 * A new kind's paging, with the defaults most APIs use, keeping `maxPages`.
 *
 * @param {string}  kind     The kind.
 * @param {?number} maxPages The paging's `maxPages` so far.
 * @return {Object} The paging.
 */
function pagingOf( kind, maxPages ) {
	const max = undefined === maxPages ? {} : { maxPages };
	switch ( kind ) {
		case 'next':
			return { kind, path: 'next', ...max };
		case 'page':
			return { kind, param: 'page', ...max };
		case 'offset':
			return { kind, param: 'offset', size: 100, ...max };
		default:
			return { kind, ...max };
	}
}

/**
 * A whole number from `min` to `max`, `undefined` for empty text, or null for anything else.
 *
 * @param {string} text What was typed.
 * @param {number} min  The least.
 * @param {number} max  The greatest.
 * @return {number|undefined|null} The number.
 */
function integerOf( text, min, max ) {
	const t = text.trim();
	if ( '' === t ) {
		return undefined;
	}
	if ( ! /^\d+$/.test( t ) ) {
		return null;
	}
	const n = Number( t );
	return n >= min && n <= max ? n : null;
}

/**
 * The paging without `key`.
 *
 * @param {Object} paging The paging.
 * @param {string} key    The key to leave out.
 * @return {Object} The paging.
 */
function without( paging, key ) {
	const { [ key ]: dropped, ...rest } = paging;
	return rest;
}

/**
 * Whether Pages applies: a saved URL source read as JSON or JSON Lines. Every saved source the
 * wizard offers is a URL source.
 *
 * @param {Object} state The wizard's state.
 * @return {boolean} Whether it does.
 */
export function offersPaging( state ) {
	const format = state.template.source?.format;
	return (
		'saved' === state.source?.kind &&
		( 'json' === format || 'jsonl' === format )
	);
}

/**
 * Pages (WordPress Task 28, EmDash `PagingSettings`): the template's `source.paging` for a URL
 * source. A change needs no new sample, which is page 1 either way. A value out of range is kept
 * out of the template; the field keeps showing it, with what it needs.
 *
 * @return {JSX.Element} The settings.
 */
export function PagingSettings() {
	const { state, dispatch, sampling } = useWizard();
	const block = state.template.source;
	const paging = block.paging;
	const kind = paging?.kind ?? 'none';
	const [ local, setErrors ] = useState( {} );
	const box = useRef( null );
	// The server's problems (review I1): from a refused fetch, or a refused sample.
	const server = {
		...pagingProblemsOf( sampling?.error?.data?.problems, FIELDS ),
		...state.pagingProblems,
	};
	const errors = Object.fromEntries(
		FIELDS.map( ( f ) => [ f, local[ f ] ?? server[ f ] ?? null ] )
	);
	// Where the server's problems are: the first refused field, else the Next page select. After
	// the wizard's own move of focus to the step's heading, which runs after this effect.
	useEffect( () => {
		if ( 0 === Object.keys( state.pagingProblems ).length ) {
			return;
		}
		const timer = setTimeout( () => {
			const field =
				box.current?.querySelector( '[aria-invalid="true"]' ) ??
				box.current?.querySelector( 'select' );
			field?.focus();
		} );
		return () => clearTimeout( timer );
	}, [ state.pagingProblems ] );
	const labels = kindLabels();
	const kinds = kindsFor( block.format );

	// The same paging again (a refused field left as it is) is no change: the server's problems stay.
	const set = ( next ) => {
		if ( JSON.stringify( next ) !== JSON.stringify( paging ?? null ) ) {
			dispatch( { type: 'pagingChanged', paging: next } );
		}
	};
	/**
	 * Applies `apply`'s change, or shows why the field's text is refused.
	 *
	 * @param {string}  field   The field.
	 * @param {?string} problem Why it is refused, or null.
	 * @param {?Object} next    The paging it makes, when not refused.
	 */
	const commit = ( field, problem, next = null ) => {
		setErrors( ( e ) => ( { ...e, [ field ]: problem } ) );
		if ( null === problem && null !== next ) {
			set( next );
		}
	};
	const range = ( min, max ) =>
		sprintf(
			/* translators: 1: the smallest number allowed, 2: the largest. */
			__( 'Enter a whole number from %1$s to %2$s.', 'flux-importer' ),
			formatNumber( min ),
			formatNumber( max )
		);
	const required = __( 'Enter a value.', 'flux-importer' );

	return (
		<fieldset className="flux-wizard-read flux-wizard-paging" ref={ box }>
			<legend>
				<h3 className="flux-wizard-section">
					{ __( 'Pages', 'flux-importer' ) }
				</h3>
			</legend>
			<p className="description">
				{ __(
					'For an API that returns its records a page at a time. The import, its dry run included, fetches every page as one feed; the sample here is page 1.',
					'flux-importer'
				) }
			</p>
			{ server[ '' ] ? <Problem text={ server[ '' ] } /> : null }
			<div className="flux-wizard-read__grid">
				<SelectControl
					__nextHasNoMarginBottom
					__next40pxDefaultSize
					label={ __( 'Next page', 'flux-importer' ) }
					help={
						'jsonl' === block.format
							? __(
									'A JSON Lines file has no document to read a next URL from: use the Link header, a page number or an offset.',
									'flux-importer'
							  )
							: undefined
					}
					value={ kind }
					options={ kinds.map( ( k ) => ( {
						value: k,
						label: labels[ k ],
					} ) ) }
					onChange={ ( next ) => {
						if ( next === kind ) {
							return;
						}
						setErrors( {} );
						set(
							'none' === next
								? null
								: pagingOf( next, paging?.maxPages )
						);
					} }
				/>
				{ 'next' === paging?.kind ? (
					<CommitField
						key={ `${ kind }:path` }
						label={ __( 'Next URL path', 'flux-importer' ) }
						help={ __(
							'Where each page names the next one: dot-separated keys, e.g. meta.next.',
							'flux-importer'
						) }
						value={ paging.path }
						error={ errors.path }
						onCommit={ ( text ) => {
							const path = text.trim();
							commit( 'path', '' === path ? required : null, {
								...paging,
								path,
							} );
						} }
					/>
				) : null }
				{ 'page' === paging?.kind || 'offset' === paging?.kind ? (
					<CommitField
						key={ `${ kind }:param` }
						label={
							'page' === paging.kind
								? __( 'Page parameter', 'flux-importer' )
								: __( 'Offset parameter', 'flux-importer' )
						}
						help={ __(
							'The query parameter set on each request.',
							'flux-importer'
						) }
						value={ paging.param }
						error={ errors.param }
						onCommit={ ( text ) => {
							const param = text.trim();
							let problem = null;
							if ( '' === param ) {
								problem = required;
							} else if (
								'offset' === paging.kind &&
								param === paging.sizeParam
							) {
								problem = __(
									'Use another name than the size parameter.',
									'flux-importer'
								);
							}
							commit( 'param', problem, { ...paging, param } );
						} }
					/>
				) : null }
				{ 'page' === paging?.kind ? (
					<CommitField
						key={ `${ kind }:start` }
						type="number"
						min={ 0 }
						label={ __( 'First page', 'flux-importer' ) }
						help={ __(
							"The first page's number, 0 or more. Leave empty for 1.",
							'flux-importer'
						) }
						value={
							undefined === paging.start
								? ''
								: String( paging.start )
						}
						error={ errors.start }
						onCommit={ ( text ) => {
							const start = integerOf(
								text,
								0,
								Number.MAX_SAFE_INTEGER
							);
							commit(
								'start',
								null === start
									? __(
											'Enter a whole number, 0 or more.',
											'flux-importer'
									  )
									: null,
								undefined === start
									? without( paging, 'start' )
									: { ...paging, start }
							);
						} }
					/>
				) : null }
				{ 'offset' === paging?.kind ? (
					<>
						<CommitField
							key={ `${ kind }:size` }
							type="number"
							min={ 1 }
							max={ PAGING_MAX_SIZE }
							label={ __( 'Page size', 'flux-importer' ) }
							help={ sprintf(
								/* translators: %s: the largest page size. */
								__(
									'Records to ask for a page, 1 to %s, sent as the size parameter. The offset moves by the records each page returns.',
									'flux-importer'
								),
								formatNumber( PAGING_MAX_SIZE )
							) }
							value={ String( paging.size ) }
							error={ errors.size }
							onCommit={ ( text ) => {
								// The size is required: empty text is out of range too.
								const size =
									integerOf( text, 1, PAGING_MAX_SIZE ) ??
									null;
								commit(
									'size',
									null === size
										? range( 1, PAGING_MAX_SIZE )
										: null,
									{ ...paging, size }
								);
							} }
						/>
						<CommitField
							key={ `${ kind }:sizeParam` }
							label={ __( 'Size parameter', 'flux-importer' ) }
							help={ __(
								'Optional. A query parameter that asks for the page size on every request.',
								'flux-importer'
							) }
							value={ paging.sizeParam ?? '' }
							error={ errors.sizeParam }
							onCommit={ ( text ) => {
								const sizeParam = text.trim();
								if ( '' === sizeParam ) {
									commit(
										'sizeParam',
										null,
										without( paging, 'sizeParam' )
									);
									return;
								}
								commit(
									'sizeParam',
									sizeParam === paging.param
										? __(
												'Use another name than the offset parameter.',
												'flux-importer'
										  )
										: null,
									{ ...paging, sizeParam }
								);
							} }
						/>
					</>
				) : null }
				{ paging ? (
					<CommitField
						key={ `${ kind }:maxPages` }
						type="number"
						min={ 1 }
						max={ PAGING_MAX_PAGES }
						label={ __( 'Most pages', 'flux-importer' ) }
						help={ sprintf(
							/* translators: 1: the most pages allowed, 2: the default. */
							__(
								'1 to %1$s; %2$s when empty. A feed with more pages fails instead of importing part of it. All pages share one 120-second limit.',
								'flux-importer'
							),
							formatNumber( PAGING_MAX_PAGES ),
							formatNumber( PAGING_DEFAULT_PAGES )
						) }
						value={
							undefined === paging.maxPages
								? ''
								: String( paging.maxPages )
						}
						error={ errors.maxPages }
						onCommit={ ( text ) => {
							const maxPages = integerOf(
								text,
								1,
								PAGING_MAX_PAGES
							);
							commit(
								'maxPages',
								null === maxPages
									? range( 1, PAGING_MAX_PAGES )
									: null,
								undefined === maxPages
									? without( paging, 'maxPages' )
									: { ...paging, maxPages }
							);
						} }
					/>
				) : null }
			</div>
		</fieldset>
	);
}
