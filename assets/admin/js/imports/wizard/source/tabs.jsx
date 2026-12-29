import {
	Button,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import {
	createSource,
	fetchSource,
	listCredentials,
	listSources,
	pageData,
	uploadFile,
} from '../api.js';
import { listKinds } from '../../home/sources/api.js';
import { guardKeyOf } from '../../publishWarning.js';
import {
	isUnavailable,
	isUrlKind,
	URL_KIND,
	unavailableText,
	whereOf,
} from '../../home/sources/display.js';
import { useWizard } from '../context.js';
import { ACCEPT, formatOf, formatOfSource } from './formats.js';

/**
 * A failure's sentence: the server's own message, which these routes write for people, or a
 * fallback.
 *
 * @param {Object} error apiFetch's error.
 * @return {string} The sentence.
 */
export const failure = ( error ) =>
	error?.message || __( 'Something went wrong. Try again.', 'flux-importer' );

/**
 * A preset's refusal: the add-on's own (`refusedBy: "extension"`, whatever its status) says the
 * preset is locked, then gives the add-on's message (design appendix §2.6); anything else as
 * `failure`.
 *
 * @param {Object} error apiFetch's error.
 * @return {string} The sentence.
 */
export function presetFailure( error ) {
	if ( 'extension' !== error?.data?.refusedBy ) {
		return failure( error );
	}
	const locked = __(
		'This preset is not available on this site.',
		'flux-importer'
	);
	return error.message ? `${ locked } ${ error.message }` : locked;
}

/** Mounted-ness, for answers that arrive after the tab is gone. */
function useLive() {
	const live = useRef( true );
	useEffect(
		() => () => {
			live.current = false;
		},
		[]
	);
	return live;
}

/**
 * Upload a file: the picker, refusing other extensions and files over the upload limit before
 * anything is sent (spec §3).
 *
 * @return {JSX.Element} The tab.
 */
export function UploadTab() {
	const { state, dispatch } = useWizard();
	const [ busy, setBusy ] = useState( '' );
	const [ problem, setProblem ] = useState( null );
	const live = useLive();
	const chosen = 'upload' === state.source?.kind ? state.source : null;

	const choose = async ( file ) => {
		if ( ! file ) {
			return;
		}
		setProblem( null );
		const format = formatOf( file.name );
		if ( null === format ) {
			setProblem(
				__(
					'Choose a CSV, JSON, JSON Lines, XML or XLSX file.',
					'flux-importer'
				)
			);
			return;
		}
		const { maxUploadBytes } = pageData();
		if ( maxUploadBytes > 0 && file.size > maxUploadBytes ) {
			setProblem(
				sprintf(
					/* translators: %s: a size such as 8 MB. */
					__(
						'The file is larger than this site takes: at most %s.',
						'flux-importer'
					),
					sizeOf( maxUploadBytes )
				)
			);
			return;
		}
		setBusy( file.name );
		try {
			const row = await uploadFile( file );
			if ( ! live.current ) {
				return;
			}
			dispatch( {
				type: 'sourceReady',
				source: {
					kind: 'upload',
					id: Number( row.id ),
					label: row.name ?? file.name,
					bytes: Number( row.size ?? file.size ),
				},
				sourceBlock: { format },
			} );
		} catch ( e ) {
			if ( live.current ) {
				setProblem( failure( e ) );
			}
		} finally {
			if ( live.current ) {
				setBusy( '' );
			}
		}
	};

	return (
		<div className="flux-wizard-tab">
			{ chosen ? (
				<p className="flux-wizard-chosen">
					<strong>{ chosen.label }</strong>{ ' ' }
					<span className="description">
						{ sizeOf( chosen.bytes ?? 0 ) }
					</span>
				</p>
			) : null }
			<p className="flux-wizard-file">
				<input
					id="flux-wizard-file"
					className="flux-wizard-file__input"
					type="file"
					accept={ ACCEPT }
					disabled={ '' !== busy }
					onChange={ ( e ) => {
						const file = e.target.files?.[ 0 ];
						e.target.value = '';
						choose( file );
					} }
				/>
				<label
					htmlFor="flux-wizard-file"
					className="components-button is-secondary flux-wizard-file__button"
				>
					{ chosen
						? __( 'Choose another file', 'flux-importer' )
						: __( 'Choose a file', 'flux-importer' ) }
				</label>
			</p>
			<p className="description">
				{ __(
					'CSV, JSON, JSON Lines (.jsonl or .ndjson), XML or XLSX.',
					'flux-importer'
				) }
			</p>
			{ busy ? (
				<p role="status" className="flux-wizard-busy">
					<Spinner />
					{ sprintf(
						/* translators: %s: a file name. */
						__( 'Uploading %s', 'flux-importer' ),
						busy
					) }
				</p>
			) : null }
			{ problem ? <Problem text={ problem } /> : null }
		</div>
	);
}

/**
 * A size in words: bytes, KB or MB.
 *
 * @param {number} bytes The size.
 * @return {string} The words.
 */
export function sizeOf( bytes ) {
	if ( bytes >= 1048576 ) {
		return sprintf(
			/* translators: %s: a number of megabytes. */
			__( '%s MB', 'flux-importer' ),
			formatNumber( Math.round( ( bytes / 1048576 ) * 10 ) / 10 )
		);
	}
	if ( bytes >= 1024 ) {
		return sprintf(
			/* translators: %s: a number of kilobytes. */
			__( '%s KB', 'flux-importer' ),
			formatNumber( Math.round( ( bytes / 1024 ) * 10 ) / 10 )
		);
	}
	return sprintf(
		/* translators: %s: a number of bytes. */
		_n( '%s byte', '%s bytes', bytes, 'flux-importer' ),
		formatNumber( bytes )
	);
}

/**
 * An inline error notice.
 *
 * @param {Object} props
 * @param {string} props.text The sentence.
 * @return {JSX.Element} The notice.
 */
export function Problem( { text } ) {
	return (
		<div
			role="alert"
			className="notice notice-error inline flux-imports-notice"
		>
			<p>{ text }</p>
		</div>
	);
}

/**
 * Fetches a saved source and makes it the wizard's data, with its provider form's format and
 * suggestion hints (`connectors.md` §2.8). The kinds are read here when the tab has none yet.
 *
 * @param {Object}    source   The source row.
 * @param {Function}  dispatch The wizard's dispatch.
 * @param {Object}    live     Whether the tab is still there.
 * @param {Function}  onStep   Called with each fetch step.
 * @param {?Object[]} [kinds]  The kinds with their forms (`sources/kinds`), when loaded.
 */
async function takeSaved( source, dispatch, live, onStep, kinds = null ) {
	const last = await fetchSource( source.id, onStep, () => live.current );
	if ( ! live.current || ! last.done ) {
		return;
	}
	let known = kinds;
	if ( null === known && ! isUrlKind( source.kind ) ) {
		known = await listKinds().catch( () => null );
		if ( ! live.current ) {
			return;
		}
	}
	const { format, confirm } = formatOfSource( source, last, known );
	const suggest = ( known ?? [] ).find( ( k ) => k.kind === source.kind )
		?.form?.suggest;
	dispatch( {
		type: 'sourceReady',
		source: {
			kind: 'saved',
			// The saved source's own kind, which decides the presets offered for it.
			sourceKind: source.kind ?? URL_KIND,
			// Which publish guard applies (`connectors.md` §2.18.5, D50, D72): its resource or draft mode.
			sourceResource: guardKeyOf( source.kind, source.config ),
			id: source.id,
			label: source.name,
			bytes: last.bytes,
			// The suggester's hints: the import key and how references match.
			...( suggest && 'object' === typeof suggest ? { suggest } : {} ),
			// A file connector's format is proposed from its path; the admin confirms it on Source.
			...( confirm
				? {
						formatToConfirm: {
							proposed: format,
							named:
								null !==
								formatOf( String( source.config?.path ?? '' ) ),
						},
				  }
				: {} ),
		},
		sourceBlock: { format },
		delimiter: source.delimiter ?? '',
	} );
}

/**
 * From a URL: Address, Name and Credential, then Fetch, which saves the source under its name and
 * fetches it (spec §3). A name taken by a source of the same address offers that source.
 *
 * @return {JSX.Element} The tab.
 */
export function UrlTab() {
	const { state, dispatch } = useWizard();
	const [ url, setUrl ] = useState( '' );
	const [ name, setName ] = useState( '' );
	const [ named, setNamed ] = useState( false );
	const [ credential, setCredential ] = useState( '' );
	const [ credentials, setCredentials ] = useState( [] );
	const [ busy, setBusy ] = useState( false );
	const [ problem, setProblem ] = useState( null );
	const [ existing, setExisting ] = useState( null );
	const live = useLive();

	useEffect( () => {
		listCredentials()
			.then( ( list ) => live.current && setCredentials( list.items ) )
			.catch( () => {} );
	}, [ live ] );

	const typed = ( value ) => {
		setUrl( value );
		setExisting( null );
		if ( ! named ) {
			try {
				const u = new URL( value );
				setName( `${ u.host }${ u.pathname }`.replace( /\/$/, '' ) );
			} catch {
				setName( '' );
			}
		}
	};

	const go = async ( source ) => {
		setBusy( true );
		try {
			await takeSaved( source, dispatch, live, () => {} );
		} catch ( e ) {
			if ( live.current ) {
				setProblem( failure( e ) );
			}
		} finally {
			if ( live.current ) {
				setBusy( false );
			}
		}
	};

	const fetchIt = async () => {
		setProblem( null );
		setExisting( null );
		setBusy( true );
		let source;
		try {
			source = await createSource( {
				name: name.trim(),
				url: url.trim(),
				...( credential ? { credential } : {} ),
				...( state.delimiter ? { delimiter: state.delimiter } : {} ),
			} );
		} catch ( e ) {
			if ( ! live.current ) {
				return;
			}
			setBusy( false );
			if ( 'name_taken' === e?.code ) {
				const list = await listSources().catch( () => ( {
					items: [],
				} ) );
				const same = list.items.find( ( s ) => s.name === name.trim() );
				if ( same && same.url === url.trim() ) {
					setExisting( same );
					return;
				}
				setProblem(
					__(
						'A saved source already has this name and fetches another address. Choose another name.',
						'flux-importer'
					)
				);
				return;
			}
			setProblem( failure( e ) );
			return;
		}
		await go( source );
	};

	return (
		<div className="flux-wizard-tab flux-wizard-form">
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				type="url"
				label={ __( 'Address', 'flux-importer' ) }
				value={ url }
				onChange={ typed }
			/>
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Name', 'flux-importer' ) }
				help={ __(
					'The source is saved under this name, so it can be fetched again later.',
					'flux-importer'
				) }
				value={ name }
				onChange={ ( v ) => {
					setNamed( true );
					setName( v );
					setExisting( null );
				} }
			/>
			<SelectControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				label={ __( 'Credential', 'flux-importer' ) }
				help={ __(
					'A header sent with the request, such as an API key. Credentials are added on the Sources tab.',
					'flux-importer'
				) }
				value={ credential }
				options={ [
					{ value: '', label: __( 'None', 'flux-importer' ) },
					// A URL source sends a header credential; a secret is a connector's (EmDash `UrlTab`).
					...credentials
						.filter( ( c ) => 'secret' !== c.kind )
						.map( ( c ) => ( {
							value: c.name,
							label: c.header
								? sprintf(
										/* translators: 1: a credential's name, 2: the header it is sent in. */
										__( '%1$s (%2$s)', 'flux-importer' ),
										c.name,
										c.header
								  )
								: c.name,
						} ) ),
				] }
				onChange={ setCredential }
			/>
			<p>
				<Button
					variant="secondary"
					isBusy={ busy }
					disabled={ busy || '' === url.trim() || '' === name.trim() }
					onClick={ fetchIt }
				>
					{ __( 'Fetch', 'flux-importer' ) }
				</Button>
			</p>
			{ existing ? (
				<div className="notice notice-info inline flux-imports-notice">
					<p>
						{ __(
							'A saved source already fetches this address under this name.',
							'flux-importer'
						) }{ ' ' }
						<Button
							variant="secondary"
							onClick={ () => go( existing ) }
						>
							{ __( 'Use the saved source', 'flux-importer' ) }
						</Button>
					</p>
				</div>
			) : null }
			{ problem ? <Problem text={ problem } /> : null }
		</div>
	);
}

/**
 * Saved source: the sources saved before, of every kind (EmDash `SavedSourceTab`); Use fetches
 * one again now. A provider's source shows its kind, host and path; one whose provider is gone
 * (its plugin was deactivated) says so and can't be used.
 *
 * @return {JSX.Element} The tab.
 */
export function SavedTab() {
	const { dispatch } = useWizard();
	const [ list, setList ] = useState( null );
	const [ kinds, setKinds ] = useState( null );
	const [ kindsFailed, setKindsFailed ] = useState( false );
	const [ busy, setBusy ] = useState( '' );
	const [ problem, setProblem ] = useState( null );
	const live = useLive();

	useEffect( () => {
		listSources()
			.then( ( l ) => {
				if ( ! live.current ) {
					return;
				}
				setList( l.items );
				// A provider's source is named with its kind's label, read only when there is one.
				if ( l.items.some( ( s ) => ! isUrlKind( s.kind ) ) ) {
					listKinds()
						.then( ( k ) => live.current && setKinds( k ) )
						.catch( () => live.current && setKindsFailed( true ) );
				}
			} )
			.catch( ( e ) => live.current && setProblem( failure( e ) ) );
	}, [ live ] );

	if ( null === list && ! problem ) {
		return (
			<p role="status" className="flux-wizard-busy">
				<Spinner />
				{ __( 'Loading saved sources', 'flux-importer' ) }
			</p>
		);
	}
	if ( list && 0 === list.length ) {
		return (
			<div className="flux-wizard-tab">
				<p>
					<strong>
						{ __( 'No saved sources', 'flux-importer' ) }
					</strong>
				</p>
				<p className="description">
					{ __(
						'A source fetched from a URL, or added on the Sources tab, is listed here.',
						'flux-importer'
					) }
				</p>
			</div>
		);
	}
	return (
		<div className="flux-wizard-tab">
			{ kindsFailed ? (
				<div className="notice notice-warning inline flux-imports-notice">
					<p>
						{ __(
							"Source kinds could not be loaded, so a connector source whose plugin is inactive can't be told apart here.",
							'flux-importer'
						) }
					</p>
				</div>
			) : null }
			{ list ? (
				<table className="wp-list-table widefat striped flux-wizard-saved">
					<thead>
						<tr>
							<th scope="col" className="column-primary">
								{ __( 'Name', 'flux-importer' ) }
							</th>
							<th scope="col">
								{ __( 'Address', 'flux-importer' ) }
							</th>
							<th scope="col">
								<span className="screen-reader-text">
									{ __( 'Actions', 'flux-importer' ) }
								</span>
							</th>
						</tr>
					</thead>
					<tbody>
						{ list.map( ( s ) => {
							const gone = isUnavailable( s, kinds );
							return (
								<tr key={ s.id } className="is-expanded">
									<td className="column-primary">
										<strong>{ s.name }</strong>
										{ gone ? (
											<span className="description flux-imports-note is-error">
												{ unavailableText( s ) }
											</span>
										) : null }
										{ ! gone && s.lastError ? (
											<span className="description flux-imports-note is-error">
												{ __(
													'Last fetch failed',
													'flux-importer'
												) }
											</span>
										) : null }
										{ ! gone &&
										! s.lastFetch &&
										! s.lastError ? (
											<span className="description flux-imports-note">
												{ __(
													'Never fetched',
													'flux-importer'
												) }
											</span>
										) : null }
									</td>
									<td
										data-colname={ __(
											'Address',
											'flux-importer'
										) }
									>
										{ isUrlKind( s.kind ) ? (
											<code>{ s.url }</code>
										) : (
											whereOf( s, kinds )
										) }
									</td>
									<td>
										<Button
											variant="secondary"
											isBusy={ busy === s.id }
											disabled={ '' !== busy || gone }
											aria-label={ sprintf(
												/* translators: %s: a source's name. */
												__( 'Use %s', 'flux-importer' ),
												s.name
											) }
											onClick={ async () => {
												setProblem( null );
												setBusy( s.id );
												try {
													await takeSaved(
														s,
														dispatch,
														live,
														() => {},
														kinds
													);
												} catch ( e ) {
													if ( live.current ) {
														setProblem(
															failure( e )
														);
													}
												} finally {
													if ( live.current ) {
														setBusy( '' );
													}
												}
											} }
										>
											{ __( 'Use', 'flux-importer' ) }
										</Button>
									</td>
								</tr>
							);
						} ) }
					</tbody>
				</table>
			) : null }
			{ problem ? <Problem text={ problem } /> : null }
		</div>
	);
}
