import {
	Button,
	SelectControl,
	Spinner,
	TextControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import {
	createSource,
	fetchSource,
	listCredentials,
	listSources,
	pageData,
	uploadFile,
} from '../api.js';
import { useWizard } from '../context.js';
import { ACCEPT, formatOf } from './formats.js';

/**
 * A failure's sentence: the server's own message, which these routes write for people, or a
 * fallback.
 *
 * @param {Object} error apiFetch's error.
 * @return {string} The sentence.
 */
export const failure = ( error ) =>
	error?.message || __( 'Something went wrong. Try again.', 'flux-importer' );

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
		__( '%s bytes', 'flux-importer' ),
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
 * Fetches a saved source and makes it the wizard's data.
 *
 * @param {Object}   source   The source row.
 * @param {Function} dispatch The wizard's dispatch.
 * @param {Object}   live     Whether the tab is still there.
 * @param {Function} onStep   Called with each fetch step.
 */
async function takeSaved( source, dispatch, live, onStep ) {
	const last = await fetchSource( source.id, onStep, () => live.current );
	if ( ! live.current || ! last.done ) {
		return;
	}
	dispatch( {
		type: 'sourceReady',
		source: {
			kind: 'saved',
			id: source.id,
			label: source.name,
			bytes: last.bytes,
		},
		sourceBlock: { format: formatOf( source.url ) ?? 'csv' },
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
				value={ credential }
				options={ [
					{ value: '', label: __( 'None', 'flux-importer' ) },
					...credentials.map( ( c ) => ( {
						value: c.name,
						label: c.name,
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
 * Saved source: the URL sources saved before; Use fetches one again now.
 *
 * @return {JSX.Element} The tab.
 */
export function SavedTab() {
	const { dispatch } = useWizard();
	const [ list, setList ] = useState( null );
	const [ busy, setBusy ] = useState( '' );
	const [ problem, setProblem ] = useState( null );
	const live = useLive();

	useEffect( () => {
		listSources()
			.then(
				( l ) =>
					live.current &&
					setList(
						l.items.filter( ( s ) => ! s.kind || 'url' === s.kind )
					)
			)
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
						'A source fetched from a URL is saved here.',
						'flux-importer'
					) }
				</p>
			</div>
		);
	}
	return (
		<div className="flux-wizard-tab">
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
						{ list.map( ( s ) => (
							<tr key={ s.id } className="is-expanded">
								<td className="column-primary">
									<strong>{ s.name }</strong>
									{ s.lastError ? (
										<span className="description flux-imports-note is-error">
											{ __(
												'Last fetch failed',
												'flux-importer'
											) }
										</span>
									) : null }
									{ ! s.lastFetch && ! s.lastError ? (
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
									<code>{ s.url }</code>
								</td>
								<td>
									<Button
										variant="secondary"
										isBusy={ busy === s.id }
										disabled={ '' !== busy }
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
													() => {}
												);
											} catch ( e ) {
												if ( live.current ) {
													setProblem( failure( e ) );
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
						) ) }
					</tbody>
				</table>
			) : null }
			{ problem ? <Problem text={ problem } /> : null }
		</div>
	);
}
