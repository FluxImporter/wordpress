import { Button } from '@wordpress/components';
import {
	createInterpolateElement,
	useEffect,
	useRef,
	useState,
} from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { LinkIcon } from '../../ui/icons.jsx';
import { EmptyState } from '../../ui/states.jsx';
import { When } from '../../ui/When.jsx';
import { PRICING_URL } from '../links.js';
import { TabContent, TabSummary } from '../TabContent.jsx';
import { fetchSource } from '../../wizard/api.js';
import {
	completeOAuth,
	listCredentials,
	listKindsAndSetups,
	OAUTH_SESSION_PREFIX,
} from './api.js';
import { resultWords } from './oauth.js';
import { Credentials } from './Credentials.jsx';
import {
	credentialsOf,
	isUnavailable,
	isUrlKind,
	kindInfo,
	unavailableText,
	whereOf,
} from './display.js';
import { SourceDialog } from './SourceDialog.jsx';

function PricingLink( { children } ) {
	return (
		<a href={ PRICING_URL } target="_blank" rel="noopener noreferrer">
			{ children }
			<span className="screen-reader-text">
				{ ' ' }
				{ __( '(opens in a new tab)', 'flux-importer' ) }
			</span>
		</a>
	);
}

/**
 * Plan P19: the free plugin's one Pro mention. It lives here, in the Sources empty state,
 * and nowhere else (wordpress.org guideline 11). A link, not a request.
 *
 * @return {JSX.Element} The line.
 */
function ProLine() {
	return (
		<p className="flux-imports-empty__text flux-imports-pro">
			{ createInterpolateElement(
				__(
					'FTP, FTPS, SFTP and SQL Server sources come with <a>Flux Importer Pro</a>.',
					'flux-importer'
				),
				{ a: <PricingLink /> }
			) }
		</p>
	);
}

/**
 * The source kinds besides URL and the add-ons' setups (`sources/kinds`): `{status, items,
 * setups, error}`. Read once; a failure leaves URL sources as they are and says that connector
 * sources can't be edited.
 *
 * @return {Object} The kinds.
 */
function useKinds() {
	const [ kinds, setKinds ] = useState( {
		status: 'loading',
		items: null,
		setups: [],
		error: null,
	} );
	useEffect( () => {
		let live = true;
		listKindsAndSetups().then(
			( { kinds: items, setups } ) =>
				live &&
				setKinds( { status: 'ready', items, setups, error: null } ),
			( error ) =>
				live &&
				setKinds( {
					status: 'failed',
					items: null,
					setups: [],
					error,
				} )
		);
		return () => {
			live = false;
		};
	}, [] );
	return kinds;
}

/**
 * The named credentials, without their values (`GET credentials`): `{status, items, error,
 * retry}`. Read once, and again after a credential or a source is saved.
 *
 * @return {Object} The credentials.
 */
function useCredentials() {
	const [ asked, setAsked ] = useState( 0 );
	const [ state, setState ] = useState( {
		status: 'loading',
		items: null,
		error: null,
	} );
	useEffect( () => {
		let live = true;
		listCredentials().then(
			( { items, oauth } ) =>
				live &&
				setState( { status: 'ready', items, oauth, error: null } ),
			( error ) =>
				live &&
				setState( ( was ) => ( {
					// A list already shown stays while it can't be read again.
					status: null === was.items ? 'failed' : 'ready',
					items: was.items,
					error,
				} ) )
		);
		return () => {
			live = false;
		};
	}, [ asked ] );
	const retry = () => {
		setState( ( was ) => ( { ...was, status: 'loading' } ) );
		setAsked( ( n ) => n + 1 );
	};
	return { ...state, retry, refresh: () => setAsked( ( n ) => n + 1 ) };
}

/**
 * Takes the `oauth` and `state` parameters off the page's address, so a reload doesn't act on
 * them again.
 */
function stripOAuthQuery() {
	const url = new URL( window.location.href );
	url.searchParams.delete( 'oauth' );
	url.searchParams.delete( 'state' );
	window.history.replaceState(
		window.history.state,
		'',
		url.pathname + url.search + url.hash
	);
}

/**
 * The sign-in this tab started for `state`, from its `sessionStorage`, or null.
 *
 * @param {string} state The state on the address.
 * @return {Object|null} `{state, tabSecret, credential}`.
 */
function startedHere( state ) {
	if ( '' === state ) {
		return null;
	}
	let kept = null;
	try {
		kept = JSON.parse(
			window.sessionStorage.getItem( OAUTH_SESSION_PREFIX + state ) ??
				'null'
		);
	} catch {
		return null;
	}
	return kept?.state === state && 'string' === typeof kept.tabSecret
		? kept
		: null;
}

/**
 * The return from a provider's sign-in (`connectors.md` §10.3 step 3): the callback sends the
 * browser to the Sources tab with `oauth=<result>`, and `state` with `complete`. Only a tab that
 * started the sign-in has its state in `sessionStorage`, and only that tab posts completion; a
 * link opened anywhere else completes nothing. The query is stripped either way.
 *
 * @param {Function} say     Shows `{text, error}`.
 * @param {Function} changed Called once a sign-in completed, to read the credentials again.
 */
function useOAuthReturn( say, changed ) {
	useEffect( () => {
		const params = new URLSearchParams( window.location.search );
		const result = params.get( 'oauth' );
		if ( null === result ) {
			return;
		}
		stripOAuthQuery();
		if ( 'complete' !== result ) {
			const words = resultWords( result );
			if ( null !== words ) {
				say( { error: true, text: words } );
			}
			return;
		}
		const state = params.get( 'state' ) ?? '';
		const kept = startedHere( state );
		if ( null === kept ) {
			return;
		}
		window.sessionStorage.removeItem( OAUTH_SESSION_PREFIX + state );
		completeOAuth( state, kept.tabSecret ).then(
			( answer ) => {
				const words =
					resultWords( answer?.result, answer?.message ) ??
					resultWords( 'error' );
				say( {
					error: 'connected' !== answer?.result,
					text:
						'connected' === answer?.result && kept.credential
							? sprintf(
									/* translators: 1: a credential's name, 2: what that means. */
									__( '%1$s: %2$s', 'flux-importer' ),
									kept.credential,
									words
							  )
							: words,
				} );
				changed();
			},
			( e ) =>
				say( {
					error: true,
					text: resultWords( 'error', e?.message ?? '' ),
				} )
		);
		// Once, when the tab opens.
		// eslint-disable-next-line react-hooks/exhaustive-deps
	}, [] );
}

/**
 * A source's credentials by name (EmDash `credentialOf`): one no longer saved says so, as its
 * fetches fail. Names only, never a value.
 *
 * @param {Object}        props
 * @param {Object}        props.row   The source.
 * @param {Object[]|null} props.saved The saved credentials, or null while unknown.
 * @return {JSX.Element} The names.
 */
function CredentialNames( { row, saved } ) {
	const names = credentialsOf( row );
	if ( 0 === names.length ) {
		return (
			<span className="description">
				{ __( 'No credential', 'flux-importer' ) }
			</span>
		);
	}
	return names.map( ( name ) =>
		null === saved || saved.some( ( c ) => c.name === name ) ? (
			<span key={ name } className="flux-imports-note">
				{ name }
			</span>
		) : (
			<span key={ name } className="flux-imports-note is-error">
				{ sprintf(
					/* translators: %s: a credential's name. */
					__( '%s (missing)', 'flux-importer' ),
					name
				) }
			</span>
		)
	);
}

/**
 * A source's last fetch (EmDash `lastFetchState`): the newer of `lastFetch` and `lastError`.
 *
 * @param {Object} props
 * @param {Object} props.row The source.
 * @return {JSX.Element} The state.
 */
function LastFetch( { row } ) {
	const { lastFetch, lastError } = row;
	if (
		lastError &&
		( ! lastFetch ||
			Date.parse( lastError.at ) > Date.parse( lastFetch.at ) )
	) {
		return (
			<span className="flux-imports-note is-error">
				{ __( 'Failed', 'flux-importer' ) }{ ' ' }
				<When iso={ lastError.at } />
				<span className="description flux-imports-note">
					{ /* The code a server such as Flux Relay named (`NOT_STAGED`), else ours. */ }
					{ lastError.remote?.code ?? lastError.code }
				</span>
			</span>
		);
	}
	if ( lastFetch ) {
		return (
			<span>
				{ __( 'Fetched', 'flux-importer' ) }{ ' ' }
				<When iso={ lastFetch.at } />
			</span>
		);
	}
	return (
		<span className="description">
			{ __( 'Never fetched', 'flux-importer' ) }
		</span>
	);
}

/**
 * The sources' table (Sources.dc.html, EmDash `SourcesTab`): each source with where it reads
 * from, its last fetch, Fetch now and Edit. A provider's source shows its kind, host and path,
 * and Edit only while its kind has a provider with a form; one whose provider is gone says so.
 *
 * @param {Object}        props
 * @param {Object[]}      props.items       The sources.
 * @param {Object[]|null} props.kinds       `sources/kinds`, or null while unknown.
 * @param {Object[]|null} props.credentials The saved credentials, or null while unknown.
 * @param {?string}       props.busy        The source being fetched.
 * @param {Function}      props.onFetch     Fetches a source now.
 * @param {Function}      props.onEdit      Opens a source's dialog.
 * @return {JSX.Element} The table.
 */
function SourcesTable( { items, kinds, credentials, busy, onFetch, onEdit } ) {
	const col = {
		source: __( 'Source', 'flux-importer' ),
		credential: __( 'Credential', 'flux-importer' ),
		lastFetch: __( 'Last fetch', 'flux-importer' ),
		actions: __( 'Actions', 'flux-importer' ),
	};
	const editable = ( row ) =>
		isUrlKind( row.kind ) ||
		null !== ( kindInfo( row.kind, kinds )?.form ?? null );
	return (
		<table className="wp-list-table widefat striped flux-imports-sources">
			<thead>
				<tr>
					<th scope="col" className="column-primary">
						{ col.source }
					</th>
					<th scope="col">{ col.credential }</th>
					<th scope="col">{ col.lastFetch }</th>
					<th scope="col">
						<span className="screen-reader-text">
							{ col.actions }
						</span>
					</th>
				</tr>
			</thead>
			<tbody>
				{ items.map( ( row ) => {
					const gone = isUnavailable( row, kinds );
					return (
						<tr key={ row.id } className="is-expanded">
							<td className="column-primary">
								<strong>{ row.name }</strong>
								<span
									className={
										isUrlKind( row.kind )
											? 'flux-imports-note flux-imports-where is-address'
											: 'flux-imports-note flux-imports-where'
									}
								>
									{ whereOf( row, kinds ) }
								</span>
								{ gone ? (
									<span className="description flux-imports-note is-error">
										{ unavailableText( row ) }
									</span>
								) : null }
							</td>
							<td data-colname={ col.credential }>
								<CredentialNames
									row={ row }
									saved={ credentials }
								/>
							</td>
							<td data-colname={ col.lastFetch }>
								<LastFetch row={ row } />
							</td>
							<td
								data-colname={ col.actions }
								className="flux-imports-sources__actions"
							>
								<Button
									variant="secondary"
									isBusy={ busy === row.id }
									disabled={ null !== busy || gone }
									aria-label={ sprintf(
										/* translators: %s: a source's name. */
										__( 'Fetch %s now', 'flux-importer' ),
										row.name
									) }
									onClick={ () => onFetch( row ) }
								>
									{ __( 'Fetch now', 'flux-importer' ) }
								</Button>
								{ editable( row ) ? (
									<Button
										variant="tertiary"
										aria-label={ sprintf(
											/* translators: %s: a source's name. */
											__( 'Edit %s', 'flux-importer' ),
											row.name
										) }
										onClick={ () => onEdit( row ) }
									>
										{ __( 'Edit', 'flux-importer' ) }
									</Button>
								) : null }
							</td>
						</tr>
					);
				} ) }
			</tbody>
		</table>
	);
}

/**
 * The Sources tab (Sources.dc.html): Add a source, then the summary line and the sources, with
 * the credentials each one uses, then the credentials themselves (EmDash `SourcesTab`). Add and
 * Edit open the source dialog; Fetch now fetches a source to its end. The line that says what was
 * saved or fetched belongs to the tab, so the list reading again does not take it away.
 *
 * @param {Object} props
 * @param {Object} props.list        The sources, from `useList`.
 * @param {Object} [props.schedules] The schedules, from `useList`.
 * @return {JSX.Element} The tab.
 */
/**
 * What the save of a source says of its schedules set to drafts (`connectors.md` §2.18.5, D72): a
 * change into a draft mode turns Publish off in each schedule of the source that had it on.
 *
 * @param {Object[]} [drafted] The schedules (`draftedSchedules` in the saved row, each `{ id, name }`).
 * @return {?string} The sentence, or null for none.
 */
export function draftedSchedulesText( drafted ) {
	const count = Array.isArray( drafted ) ? drafted.length : 0;
	if ( count < 1 ) {
		return null;
	}
	return sprintf(
		/* translators: %d: how many schedules. */
		_n(
			'%d schedule of this source now saves drafts. Turn Publish on in the schedule if you want drafts published.',
			'%d schedules of this source now save drafts. Turn Publish on in a schedule if you want drafts published.',
			count,
			'flux-importer'
		),
		count
	);
}

export function SourcesTab( { list, schedules } ) {
	const kinds = useKinds();
	const credentials = useCredentials();
	const [ dialog, setDialog ] = useState( null );
	const [ said, setSaid ] = useState( null );
	const [ fetching, setFetching ] = useState( null );
	useOAuthReturn( setSaid, () => credentials.refresh() );
	// Fetch now stops stepping once the tab is gone, as the wizard's Saved tab does.
	const live = useRef( true );
	useEffect(
		() => () => {
			live.current = false;
		},
		[]
	);
	const n = list.total;
	// Shown once the list has loaded, and kept while it reads again after a save.
	const toolbar =
		'ready' === list.status || ( 'loading' === list.status && said );

	const fetchOne = async ( row ) => {
		setFetching( row.id );
		setSaid( null );
		try {
			const outcome = await fetchSource(
				row.id,
				() => {},
				() => live.current
			);
			if ( ! live.current ) {
				return;
			}
			setSaid( {
				error: false,
				text: outcome.changed
					? sprintf(
							/* translators: %s: a source's name. */
							__( 'Fetched %s: new content.', 'flux-importer' ),
							row.name
					  )
					: sprintf(
							/* translators: %s: a source's name. */
							__(
								'Fetched %s: no change since the last fetch.',
								'flux-importer'
							),
							row.name
					  ),
			} );
		} catch ( e ) {
			if ( ! live.current ) {
				return;
			}
			setSaid( {
				error: true,
				text: sprintf(
					/* translators: 1: a source's name, 2: why the fetch failed. */
					__( '%1$s could not be fetched: %2$s', 'flux-importer' ),
					row.name,
					e?.message || __( 'the request failed.', 'flux-importer' )
				),
			} );
		} finally {
			if ( live.current ) {
				setFetching( null );
				// The fetch saved its result, or its failure, on the row either way.
				list.refresh?.();
			}
		}
	};

	return (
		<>
			{ toolbar ? (
				<div className="flux-imports-toolbar">
					<Button
						variant="secondary"
						onClick={ () => {
							setSaid( null );
							setDialog( { source: undefined } );
						} }
					>
						{ __( 'Add a source', 'flux-importer' ) }
					</Button>
					{ said ? (
						<p
							role={ said.error ? 'alert' : 'status' }
							className={
								said.error
									? 'flux-imports-toolbar__status is-error'
									: 'flux-imports-toolbar__status'
							}
						>
							{ said.text }
						</p>
					) : null }
				</div>
			) : null }
			{ 'failed' === kinds.status &&
			list.items.some( ( r ) => ! isUrlKind( r.kind ) ) ? (
				<div className="notice notice-warning inline flux-imports-notice">
					<p>
						{ __(
							"Source kinds could not be loaded, so connector sources can't be edited.",
							'flux-importer'
						) }
					</p>
				</div>
			) : null }
			{ dialog ? (
				<SourceDialog
					source={ dialog.source }
					kinds={ kinds.items }
					setups={ kinds.setups }
					schedules={ schedules?.items ?? [] }
					onClose={ () => setDialog( null ) }
					onSaved={ ( row, message ) => {
						setDialog( null );
						// A provider's source may have saved its secrets as credentials.
						credentials.refresh();
						const saved = sprintf(
							/* translators: %s: the saved source's name. */
							__( 'Saved %s.', 'flux-importer' ),
							row.name
						);
						// connectors.md §2.18.5 (D72): a change into a draft mode set its schedules to drafts.
						const drafted = draftedSchedulesText(
							row.draftedSchedules
						);
						const warnings = row.warnings ?? [];
						setSaid( {
							// A schedule the save couldn't set to drafts still publishes: said as an alert.
							error: warnings.length > 0,
							// A setup's own words, such as the Flux Relay version it reached, and a
							// schedule the save couldn't set to drafts.
							text: [ saved, message, drafted, ...warnings ]
								.filter( Boolean )
								.join( ' ' ),
						} );
						list.retry();
						if ( drafted ) {
							schedules?.refresh?.();
						}
					} }
				/>
			) : null }
			<TabContent
				list={ list }
				loadingLabel={ __( 'Loading sources', 'flux-importer' ) }
				failedTitle={ __(
					'Sources could not be loaded.',
					'flux-importer'
				) }
				empty={
					// With other kinds (Pro's connectors), not only URLs, and no pitch for what is installed.
					( kinds.items ?? [] ).length > 0 ? (
						<EmptyState
							icon={ <LinkIcon /> }
							title={ __( 'No sources yet', 'flux-importer' ) }
							text={ __(
								'Feeds and files that imports and schedules fetch.',
								'flux-importer'
							) }
						/>
					) : (
						<EmptyState
							icon={ <LinkIcon /> }
							title={ __(
								'No URL sources yet',
								'flux-importer'
							) }
							text={ __(
								'Feeds that imports and schedules fetch.',
								'flux-importer'
							) }
						>
							{ 'ready' === kinds.status ? <ProLine /> : null }
						</EmptyState>
					)
				}
				summary={
					<TabSummary
						lead={ sprintf(
							/* translators: %s: a number of sources. */
							_n( '%s source', '%s sources', n, 'flux-importer' ),
							formatNumber( n )
						) }
					/>
				}
			>
				<SourcesTable
					items={ list.items }
					kinds={ kinds.items }
					credentials={
						'ready' === credentials.status
							? credentials.items
							: null
					}
					busy={ fetching }
					onFetch={ fetchOne }
					onEdit={ ( row ) => {
						setSaid( null );
						setDialog( { source: row } );
					} }
				/>
			</TabContent>
			{ 'ready' === list.status ? (
				<Credentials
					credentials={ credentials }
					sources={ list.items }
					onChanged={ credentials.refresh }
					onStale={ () => list.refresh?.() }
				/>
			) : null }
		</>
	);
}
