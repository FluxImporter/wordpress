import {
	Button,
	Modal,
	Notice,
	RadioControl,
	SelectControl,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { LoadFailed, LoadingRows } from '../../ui/states.jsx';
import {
	connectOAuth,
	deleteCredential,
	disconnectOAuth,
	setCredential,
} from './api.js';
import { credentialsOf } from './display.js';
import {
	isOAuth,
	needsSecret,
	oauthFields,
	oauthUse,
	profileLabel,
	profileOf,
	revocable,
	revokeWords,
	sentences,
	SHOP,
} from './oauth.js';

/** A credential's name (`CredentialStore::NAME`, EmDash `CREDENTIAL_NAME`). */
export const CREDENTIAL_NAME = /^[a-z0-9-]{1,64}$/;

/** An HTTP header name (`CredentialStore::HEADER_NAME`, EmDash `HEADER_NAME`). */
export const HEADER_NAME = /^[!#$%&'*+\-.^_`|~0-9A-Za-z]{1,100}$/;

/** The write-only line under the section's title and in the dialog (EmDash `credentialsHint`). */
const hint = () =>
	__(
		'Write-only. Values are stored on the site and never shown again.',
		'flux-importer'
	);

/**
 * The names of the sources that use a credential (EmDash `usedBy`).
 *
 * @param {Object[]} sources The sources.
 * @param {string}   name    The credential.
 * @return {string[]} Their names.
 */
export const usedBy = ( sources, name ) =>
	sources
		.filter( ( s ) => credentialsOf( s ).includes( name ) )
		.map( ( s ) => s.name );

/**
 * How a credential is used, for its row: a header's name, Secret, or how an OAuth credential
 * signs in.
 *
 * @param {Object} c The credential.
 * @return {string} The words.
 */
function credentialUse( c ) {
	if ( isOAuth( c ) ) {
		return oauthUse( c );
	}
	if ( 'secret' === c.kind ) {
		return __( 'Secret, for connectors such as SFTP', 'flux-importer' );
	}
	return sprintf(
		/* translators: %s: an HTTP header name, such as Authorization. */
		__( 'Sent in the %s header', 'flux-importer' ),
		c.header ?? ''
	);
}

/**
 * Replace's name for a credential: Edit for an OAuth credential, whose fields can change.
 *
 * @param {Object} c The credential.
 * @return {string} The label.
 */
function editLabel( c ) {
	if ( isOAuth( c ) ) {
		return sprintf(
			/* translators: %s: a credential's name. */
			__( 'Edit the credential %s', 'flux-importer' ),
			c.name
		);
	}
	return sprintf(
		/* translators: %s: a credential's name. */
		__( 'Replace the credential %s', 'flux-importer' ),
		c.name
	);
}

/**
 * Connect's accessible name: Reconnect once a sign-in was made.
 *
 * @param {Object} c The credential.
 * @return {string} The label.
 */
function connectLabel( c ) {
	if ( c.connected || c.needsReconnect ) {
		return sprintf(
			/* translators: %s: a credential's name. */
			__( 'Reconnect %s', 'flux-importer' ),
			c.name
		);
	}
	return sprintf(
		/* translators: %s: a credential's name. */
		__( 'Connect %s', 'flux-importer' ),
		c.name
	);
}

/**
 * Why a credential request failed, in words: the server's message, else a general one.
 *
 * @param {Object} error apiFetch's error.
 * @return {string} The sentence.
 */
const failure = ( error ) =>
	error?.message || __( 'The request failed.', 'flux-importer' );

/**
 * The redirect URL to register with a provider, with a Copy button (`connectors.md` §10.3).
 *
 * @param {Object} props
 * @param {string} props.uri The site's redirect URL.
 * @return {JSX.Element} The field.
 */
function RedirectUrl( { uri } ) {
	const [ copied, setCopied ] = useState( false );
	return (
		<div className="flux-imports-field">
			<p className="flux-imports-field__label">
				{ __( 'Redirect URL', 'flux-importer' ) }
			</p>
			<p className="flux-imports-field__row">
				<code className="flux-imports-field__pin">{ uri }</code>
				<Button
					variant="secondary"
					size="small"
					onClick={ () => {
						window.navigator.clipboard?.writeText( uri ).then(
							() => setCopied( true ),
							() => {}
						);
					} }
				>
					{ copied
						? __( 'Copied', 'flux-importer' )
						: __( 'Copy', 'flux-importer' ) }
				</Button>
			</p>
			<p className="description flux-imports-field__help">
				{ __(
					"Register this address with the provider as the app's redirect URL.",
					'flux-importer'
				) }
			</p>
		</div>
	);
}

/**
 * Whether an OAuth credential's fields can be saved: the required ones filled, a Shopify shop's
 * domain well formed, and the client secret typed when it is needed and none is saved.
 *
 * @param {Object}  opts
 * @param {string}  opts.kind      The kind.
 * @param {string}  opts.profile   The profile.
 * @param {Object}  opts.fields    The fields typed.
 * @param {string}  opts.value     The client secret typed.
 * @param {boolean} opts.hasSecret Whether one is saved.
 * @return {boolean} Whether they are ready.
 */
function oauthReady( { kind, profile, fields, value, hasSecret } ) {
	const filled = oauthFields( kind, profile ).every(
		( f ) => ! f.required || '' !== ( fields[ f.name ] ?? '' ).trim()
	);
	const shopOk =
		'shopify' !== profile ||
		SHOP.test( ( fields.shop ?? '' ).trim().toLowerCase() );
	const secretOk =
		! needsSecret( kind, profile ) || hasSecret || '' !== value;
	return filled && shopOk && secretOk;
}

/**
 * Adds a credential, or replaces one (EmDash `CredentialDialog` and `CredentialForm`). Replacing,
 * the name and kind are fixed and the value is focused; the header may change. A value is typed
 * into a password input (a textarea for a secret), sent once and cleared whatever the answer, and
 * never read back: no route returns it.
 *
 * With Flux Importer Pro's OAuth protocol registered (`oauth`), the dialog also offers the two
 * OAuth kinds: a profile the protocol offers, its fields (a shop for Shopify), the client secret
 * (blank keeps the saved one), and for a sign-in the redirect URL to register.
 *
 * @param {Object}   props
 * @param {Object}   props.editing `{name, kind, header, fields, hasSecret, replacing}`.
 * @param {string[]} props.taken   The names already saved.
 * @param {Object}   [props.oauth] `{profiles, redirectUri}`, when OAuth can be used.
 * @param {Function} props.onClose Closes the dialog.
 * @param {Function} props.onSaved Called with the saved name, and the server's `revoke` answer.
 * @return {JSX.Element} The dialog.
 */
function CredentialDialog( { editing, taken, oauth, onClose, onSaved } ) {
	const { replacing } = editing;
	const [ name, setName ] = useState( editing.name );
	const [ kind, setKind ] = useState( editing.kind );
	const [ header, setHeader ] = useState( editing.header );
	const [ profile, setProfile ] = useState(
		editing.fields?.profile ?? 'generic'
	);
	const [ fields, setFields ] = useState( editing.fields ?? {} );
	const [ clientAuth, setClientAuth ] = useState(
		editing.fields?.clientAuth ?? 'basic'
	);
	const [ value, setValue ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const sending = useRef( false );
	const valueRef = useRef( null );
	const secret = 'secret' === kind;
	const oauthKind = isOAuth( { kind } );
	const hasSecret = replacing && true === editing.hasSecret;

	// Replacing, the name and header are known: the value is what to type.
	useEffect( () => {
		if ( replacing ) {
			valueRef.current?.focus?.();
		}
	}, [ replacing ] );

	const profiles = oauthKind ? oauth?.profiles?.[ kind ] ?? [] : [];
	const asked = oauthKind ? oauthFields( kind, profile ) : [];
	// A generic credential chooses how the client authenticates; a sign-in only with a secret.
	const choosesAuth =
		oauthKind &&
		'generic' === profile &&
		( 'oauth2-client' === kind || hasSecret || '' !== value );

	const clash = ! replacing && taken.includes( name );
	let kindReady = ( secret || HEADER_NAME.test( header ) ) && '' !== value;
	if ( oauthKind ) {
		kindReady =
			profiles.includes( profile ) &&
			oauthReady( { kind, profile, fields, value, hasSecret } );
	}
	const ready = CREDENTIAL_NAME.test( name ) && ! clash && kindReady;

	const body = () => {
		if ( ! oauthKind ) {
			return secret ? { kind: 'secret', value } : { header, value };
		}
		const sent = { profile };
		for ( const f of asked ) {
			const text = ( fields[ f.name ] ?? '' ).trim();
			if ( '' !== text ) {
				sent[ f.name ] = 'shop' === f.name ? text.toLowerCase() : text;
			}
		}
		if ( choosesAuth ) {
			sent.clientAuth = clientAuth;
		}
		return {
			kind,
			fields: sent,
			...( '' === value ? {} : { clientSecret: value } ),
		};
	};

	const save = async ( event ) => {
		event.preventDefault();
		if ( ! ready || sending.current ) {
			return;
		}
		sending.current = true;
		setBusy( true );
		setError( null );
		let saved = false;
		let revoke = null;
		try {
			const answer = await setCredential( name, body() );
			revoke = answer?.revoke ?? null;
			saved = true;
		} catch ( e ) {
			setError( failure( e ) );
		} finally {
			// The value is never kept after the call, whatever its outcome.
			setValue( '' );
			setBusy( false );
			sending.current = false;
		}
		if ( saved ) {
			onSaved( name, revoke );
		}
	};

	let nameHelp = __(
		'Lowercase letters, digits and hyphens, up to 64.',
		'flux-importer'
	);
	if ( clash ) {
		nameHelp = __(
			'A credential with this name exists: use Replace on its row.',
			'flux-importer'
		);
	}

	const kinds = [
		{
			value: 'header',
			label: __( 'Sent as a header', 'flux-importer' ),
		},
		{
			value: 'secret',
			label: __( 'Secret', 'flux-importer' ),
		},
	];
	if ( oauth ) {
		kinds.push(
			{
				value: 'oauth2-client',
				label: __( 'OAuth client credentials', 'flux-importer' ),
			},
			{
				value: 'oauth2-code',
				label: __( 'OAuth sign-in', 'flux-importer' ),
			}
		);
	}

	let title = __( 'Add a credential', 'flux-importer' );
	if ( replacing ) {
		title = editLabel( editing );
	}

	let valueFields;
	if ( oauthKind ) {
		let secretHelp = __(
			'Stored on the site and never shown again.',
			'flux-importer'
		);
		if ( hasSecret ) {
			secretHelp = __(
				'Leave blank to keep the saved one.',
				'flux-importer'
			);
		} else if ( ! needsSecret( kind, profile ) ) {
			secretHelp = __(
				'Leave blank for a public client that signs in with PKCE alone.',
				'flux-importer'
			);
		}
		valueFields = (
			<>
				<SelectControl
					__nextHasNoMarginBottom
					label={ __( 'Provider', 'flux-importer' ) }
					value={ profile }
					disabled={ replacing }
					options={ profiles.map( ( p ) => ( {
						value: p,
						label: profileLabel( p ),
					} ) ) }
					onChange={ setProfile }
				/>
				{ asked.map( ( f ) => (
					<TextControl
						key={ f.name }
						__nextHasNoMarginBottom
						label={
							f.required
								? sprintf(
										/* translators: %s: a field's label. */
										__( '%s (required)', 'flux-importer' ),
										f.label
								  )
								: f.label
						}
						help={ f.help }
						autoComplete="off"
						spellCheck={ false }
						value={ fields[ f.name ] ?? '' }
						onChange={ ( v ) =>
							setFields( { ...fields, [ f.name ]: v } )
						}
					/>
				) ) }
				<TextControl
					__nextHasNoMarginBottom
					ref={ valueRef }
					label={ __( 'Client secret', 'flux-importer' ) }
					help={ secretHelp }
					type="password"
					autoComplete="new-password"
					spellCheck={ false }
					value={ value }
					onChange={ setValue }
				/>
				{ choosesAuth ? (
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Client authentication', 'flux-importer' ) }
						value={ clientAuth }
						options={ [
							{
								value: 'basic',
								label: __( 'HTTP Basic', 'flux-importer' ),
							},
							{
								value: 'post',
								label: __(
									'In the request body',
									'flux-importer'
								),
							},
						] }
						onChange={ setClientAuth }
					/>
				) : null }
				{ 'oauth2-code' === kind && oauth?.redirectUri ? (
					<RedirectUrl uri={ oauth.redirectUri } />
				) : null }
			</>
		);
	} else if ( secret ) {
		valueFields = (
			<TextareaControl
				__nextHasNoMarginBottom
				ref={ valueRef }
				label={ __( 'Value', 'flux-importer' ) }
				help={ __(
					'Multi-line text, such as a private key. Stored on the site and never shown again.',
					'flux-importer'
				) }
				rows={ 6 }
				className="flux-imports-field__mono"
				autoComplete="off"
				spellCheck={ false }
				value={ value }
				onChange={ setValue }
			/>
		);
	} else {
		valueFields = (
			<>
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Header', 'flux-importer' ) }
					help={ __(
						'The header the value is sent in, such as Authorization.',
						'flux-importer'
					) }
					maxLength={ 100 }
					autoComplete="off"
					spellCheck={ false }
					value={ header }
					onChange={ setHeader }
				/>
				<TextControl
					__nextHasNoMarginBottom
					ref={ valueRef }
					label={ __( 'Value', 'flux-importer' ) }
					help={ __(
						'Stored on the site and never shown again.',
						'flux-importer'
					) }
					type="password"
					autoComplete="new-password"
					spellCheck={ false }
					value={ value }
					onChange={ setValue }
				/>
			</>
		);
	}

	return (
		<Modal
			title={ title }
			onRequestClose={ busy ? () => {} : onClose }
			className="flux-admin flux-imports-dialog"
		>
			<form onSubmit={ save } className="flux-imports-dialog__form">
				<p>{ hint() }</p>
				{ error ? (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) : null }
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Name', 'flux-importer' ) }
					help={ nameHelp }
					maxLength={ 64 }
					autoComplete="off"
					spellCheck={ false }
					readOnly={ replacing }
					aria-invalid={ clash ? true : undefined }
					className={ clash ? 'has-error' : undefined }
					value={ name }
					onChange={ setName }
				/>
				{ replacing ? null : (
					<RadioControl
						className="flux-imports-dialog__choices"
						label={ __( 'Kind', 'flux-importer' ) }
						selected={ kind }
						options={ kinds }
						onChange={ ( k ) => {
							setKind( k );
							const offered = oauth?.profiles?.[ k ] ?? [];
							if (
								offered.length > 0 &&
								! offered.includes( profile )
							) {
								setProfile( offered[ 0 ] );
							}
						} }
					/>
				) }
				{ valueFields }
				<div className="flux-imports-dialog__actions">
					<Button
						variant="tertiary"
						disabled={ busy }
						onClick={ onClose }
					>
						{ __( 'Cancel', 'flux-importer' ) }
					</Button>
					<Button
						variant="primary"
						type="submit"
						isBusy={ busy }
						disabled={ ! ready }
					>
						{ __( 'Save credential', 'flux-importer' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}

/**
 * Delete the credential {name}: asked first, naming the sources that use it (EmDash's
 * `ConfirmDialog` with `credUsedBy`). The route refuses a credential in use unless asked to force
 * it, which this dialog does once it has said so.
 *
 * @param {Object}   props
 * @param {string}   props.name      The credential.
 * @param {?Object}  props.c         The credential as listed.
 * @param {boolean}  props.pro       Whether the OAuth protocol is registered.
 * @param {string[]} props.users     The sources that use it.
 * @param {boolean}  props.busy      Whether the delete is under way.
 * @param {?string}  props.error     Why the last try failed.
 * @param {Function} props.onCancel  Keeps it.
 * @param {Function} props.onConfirm Deletes it.
 * @return {JSX.Element} The dialog.
 */
function ConfirmDelete( {
	name,
	c,
	pro,
	users,
	busy,
	error,
	onCancel,
	onConfirm,
} ) {
	return (
		<Modal
			title={ sprintf(
				/* translators: %s: a credential's name. */
				__( 'Delete the credential %s', 'flux-importer' ),
				name
			) }
			onRequestClose={ busy ? () => {} : onCancel }
			className="flux-admin flux-imports-dialog"
		>
			<div className="flux-imports-dialog__form">
				<p>
					{ __(
						'The credential is removed from the site. This cannot be undone.',
						'flux-importer'
					) }
				</p>
				{ 0 === users.length ? (
					<p>{ __( 'No source uses it.', 'flux-importer' ) }</p>
				) : (
					<div className="notice notice-warning inline flux-imports-notice">
						<p>
							{ sprintf(
								/* translators: %s: the names of the sources that use the credential. */
								__(
									'Sources that use it: %s. Their fetches will fail until the credential is set again, and schedules that read them will pause.',
									'flux-importer'
								),
								users.join( ', ' )
							) }
						</p>
					</div>
				) }
				{ revocable( c ) && ! pro ? (
					<div className="notice notice-warning inline flux-imports-notice">
						<p>
							{ sprintf(
								/* translators: %s: the provider, such as Google. */
								__(
									"Flux Importer can't revoke this sign-in without Pro. Remove its access in your %s account.",
									'flux-importer'
								),
								profileLabel( profileOf( c ) )
							) }
						</p>
					</div>
				) : null }
				{ error ? (
					<div
						className="notice notice-error inline flux-imports-notice"
						role="alert"
					>
						<p>{ error }</p>
					</div>
				) : null }
				<div className="flux-imports-dialog__actions">
					<Button
						variant="tertiary"
						disabled={ busy }
						onClick={ onCancel }
					>
						{ __( 'Cancel', 'flux-importer' ) }
					</Button>
					<Button
						variant="primary"
						isDestructive
						isBusy={ busy }
						onClick={ onConfirm }
					>
						{ __( 'Delete', 'flux-importer' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}

/**
 * An OAuth credential's state, under how it signs in: whether a sign-in is connected, or must be
 * made again, and whether Flux Importer Pro is there to use it.
 *
 * @param {Object}  props
 * @param {Object}  props.c   The credential.
 * @param {boolean} props.pro Whether the OAuth protocol is registered.
 * @return {JSX.Element|null} The note.
 */
function OAuthState( { c, pro } ) {
	if ( ! pro ) {
		return (
			<span className="description flux-imports-note is-error">
				{ __( 'Needs Flux Importer Pro to be used.', 'flux-importer' ) }
			</span>
		);
	}
	if ( 'oauth2-code' !== c.kind ) {
		return null;
	}
	if ( c.needsReconnect ) {
		return (
			<span className="description flux-imports-note is-error">
				{ __(
					'The provider no longer accepts the saved sign-in: reconnect.',
					'flux-importer'
				) }
			</span>
		);
	}
	return (
		<span className="description flux-imports-note">
			{ c.connected
				? __( 'Connected', 'flux-importer' )
				: __( 'Not connected yet', 'flux-importer' ) }
		</span>
	);
}

/**
 * The credentials below the sources (Sources.dc.html, EmDash `home/sources/Credentials.tsx`):
 * each one's name, how it is sent (a header's name, Secret, or how an OAuth credential signs
 * in), how many sources use it and a masked value, with Replace (Edit for OAuth) and Delete, and
 * for an OAuth sign-in Connect, Reconnect and Disconnect. "Add a credential" and Replace open a
 * dialog. No value ever reaches the browser: the list route has none.
 *
 * @param {Object}   props
 * @param {Object}   props.credentials `{status, items, oauth?, error, retry}` from
 *                                     `useCredentials`.
 * @param {Object[]} props.sources     The saved sources, to say which use each credential.
 * @param {Function} props.onChanged   Called after a save or a delete, to read the list again.
 * @param {Function} [props.onStale]   Called when the server knows of sources the tab doesn't.
 * @return {JSX.Element} The section.
 */
export function Credentials( { credentials, sources, onChanged, onStale } ) {
	const [ editing, setEditing ] = useState( null );
	const [ deleting, setDeleting ] = useState( null );
	// The sources the route named when it refused the delete (`credential_in_use`): the tab's list
	// may be older than the server's, so the dialog then says what the server said.
	const [ inUse, setInUse ] = useState( null );
	const [ deleteError, setDeleteError ] = useState( null );
	const [ busy, setBusy ] = useState( false );
	// `{text, error}`: what the last action did.
	const [ said, setSaid ] = useState( null );
	const [ signing, setSigning ] = useState( null );
	const items = credentials.items ?? [];
	const oauth = credentials.oauth;

	const connect = async ( name ) => {
		setSaid( null );
		setSigning( name );
		try {
			await connectOAuth( name );
		} catch ( e ) {
			setSigning( null );
			setSaid( { error: true, text: failure( e ) } );
		}
	};

	const disconnect = async ( name ) => {
		setSaid( null );
		setSigning( name );
		try {
			await disconnectOAuth( name );
			setSaid( {
				error: false,
				text: sprintf(
					/* translators: %s: a credential's name. */
					__( 'Disconnected %s.', 'flux-importer' ),
					name
				),
			} );
			onChanged();
		} catch ( e ) {
			setSaid( { error: true, text: failure( e ) } );
		} finally {
			setSigning( null );
		}
	};

	const remove = async () => {
		if ( null === deleting || busy ) {
			return;
		}
		setBusy( true );
		setDeleteError( null );
		try {
			// The dialog named the sources that use it: the route may delete it anyway.
			const answer = await deleteCredential(
				deleting,
				( inUse ?? usedBy( sources, deleting ) ).length > 0
			);
			setSaid( {
				error: false,
				text: sentences(
					sprintf(
						/* translators: %s: a credential's name. */
						__( 'Deleted the credential %s.', 'flux-importer' ),
						deleting
					),
					revokeWords(
						answer?.revoke,
						items.find( ( c ) => c.name === deleting )
					)
				),
			} );
			setDeleting( null );
			setInUse( null );
			onChanged();
		} catch ( e ) {
			const named = e?.data?.sources;
			if ( 'credential_in_use' === e?.code && Array.isArray( named ) ) {
				// A source took it up since the tab loaded: warn with the server's list; the next
				// Delete sends force.
				setInUse( named.map( String ) );
				onStale?.();
			} else {
				setDeleteError( failure( e ) );
			}
		} finally {
			setBusy( false );
		}
	};

	let body;
	if ( 'loading' === credentials.status ) {
		body = (
			<LoadingRows
				label={ __( 'Loading credentials', 'flux-importer' ) }
				rows={ 2 }
			/>
		);
	} else if ( 'failed' === credentials.status ) {
		body = (
			<LoadFailed
				title={ __(
					'Credentials could not be loaded.',
					'flux-importer'
				) }
				error={ credentials.error }
				onRetry={ credentials.retry }
			/>
		);
	} else if ( 0 === items.length ) {
		body = (
			<p className="description">
				{ __( 'No credentials yet', 'flux-importer' ) }
			</p>
		);
	} else {
		const col = {
			name: __( 'Credential', 'flux-importer' ),
			use: __( 'Used for', 'flux-importer' ),
			value: __( 'Value', 'flux-importer' ),
			actions: __( 'Actions', 'flux-importer' ),
		};
		body = (
			<table className="wp-list-table widefat striped flux-imports-sources flux-imports-credentials">
				<thead>
					<tr>
						<th scope="col" className="column-primary">
							{ col.name }
						</th>
						<th scope="col">{ col.use }</th>
						<th scope="col">{ col.value }</th>
						<th scope="col">
							<span className="screen-reader-text">
								{ col.actions }
							</span>
						</th>
					</tr>
				</thead>
				<tbody>
					{ items.map( ( c ) => {
						const count = usedBy( sources, c.name ).length;
						return (
							<tr key={ c.name } className="is-expanded">
								<td className="column-primary">
									<strong className="flux-imports-where is-address">
										{ c.name }
									</strong>
									{ c.needsValue ? (
										<span className="description flux-imports-note is-error">
											{ __(
												'Its value can no longer be read on this site: replace it.',
												'flux-importer'
											) }
										</span>
									) : null }
								</td>
								<td data-colname={ col.use }>
									{ credentialUse( c ) }
									{ isOAuth( c ) ? (
										<OAuthState c={ c } pro={ !! oauth } />
									) : null }
									<span className="description flux-imports-note">
										{ 0 === count
											? __(
													'Not used yet',
													'flux-importer'
											  )
											: sprintf(
													/* translators: %s: a number of sources. */
													_n(
														'Used by %s source',
														'Used by %s sources',
														count,
														'flux-importer'
													),
													formatNumber( count )
											  ) }
									</span>
								</td>
								<td data-colname={ col.value }>
									<span
										aria-hidden="true"
										className="flux-imports-where is-address"
									>
										{ '•'.repeat( 8 ) }
									</span>
									<span className="screen-reader-text">
										{ __(
											'Value hidden',
											'flux-importer'
										) }
									</span>
								</td>
								<td
									data-colname={ col.actions }
									className="flux-imports-sources__actions"
								>
									{ oauth && 'oauth2-code' === c.kind ? (
										<Button
											variant="primary"
											isBusy={ signing === c.name }
											disabled={ null !== signing }
											aria-label={ connectLabel( c ) }
											onClick={ () => connect( c.name ) }
										>
											{ c.connected || c.needsReconnect
												? __(
														'Reconnect',
														'flux-importer'
												  )
												: __(
														'Connect',
														'flux-importer'
												  ) }
										</Button>
									) : null }
									{ oauth &&
									'oauth2-code' === c.kind &&
									c.connected ? (
										<Button
											variant="secondary"
											disabled={ null !== signing }
											aria-label={ sprintf(
												/* translators: %s: a credential's name. */
												__(
													'Disconnect %s',
													'flux-importer'
												),
												c.name
											) }
											onClick={ () =>
												disconnect( c.name )
											}
										>
											{ __(
												'Disconnect',
												'flux-importer'
											) }
										</Button>
									) : null }
									<Button
										variant="secondary"
										disabled={ isOAuth( c ) && ! oauth }
										aria-label={ editLabel( c ) }
										onClick={ () => {
											setSaid( null );
											setEditing( {
												name: c.name,
												kind: c.kind,
												header: c.header ?? '',
												fields: c.fields ?? {},
												hasSecret: true === c.hasSecret,
												replacing: true,
											} );
										} }
									>
										{ isOAuth( c )
											? __( 'Edit', 'flux-importer' )
											: __( 'Replace', 'flux-importer' ) }
									</Button>
									<Button
										variant="tertiary"
										isDestructive
										aria-label={ sprintf(
											/* translators: %s: a credential's name. */
											__(
												'Delete the credential %s',
												'flux-importer'
											),
											c.name
										) }
										onClick={ () => {
											setSaid( null );
											setDeleteError( null );
											setInUse( null );
											setDeleting( c.name );
										} }
									>
										{ __( 'Delete', 'flux-importer' ) }
									</Button>
								</td>
							</tr>
						);
					} ) }
				</tbody>
			</table>
		);
	}

	return (
		<section
			className="flux-imports-section"
			aria-labelledby="flux-imports-credentials-title"
		>
			<h2
				id="flux-imports-credentials-title"
				className="flux-imports-section__title"
			>
				{ __( 'Credentials', 'flux-importer' ) }
			</h2>
			<p className="description">{ hint() }</p>
			<div className="flux-imports-toolbar">
				<Button
					variant="secondary"
					disabled={ 'ready' !== credentials.status }
					onClick={ () => {
						setSaid( null );
						setEditing( {
							name: '',
							kind: 'header',
							header: '',
							fields: {},
							replacing: false,
						} );
					} }
				>
					{ __( 'Add a credential', 'flux-importer' ) }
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
			{ body }
			{ editing ? (
				<CredentialDialog
					editing={ editing }
					taken={ items.map( ( c ) => c.name ) }
					oauth={ oauth }
					onClose={ () => setEditing( null ) }
					onSaved={ ( name, revoke ) => {
						setEditing( null );
						setSaid( {
							error: false,
							text: sentences(
								sprintf(
									/* translators: %s: a credential's name. */
									__(
										'Saved the credential %s.',
										'flux-importer'
									),
									name
								),
								revokeWords( revoke, editing )
							),
						} );
						onChanged();
					} }
				/>
			) : null }
			{ null === deleting ? null : (
				<ConfirmDelete
					name={ deleting }
					c={ items.find( ( c ) => c.name === deleting ) }
					pro={ !! oauth }
					users={ inUse ?? usedBy( sources, deleting ) }
					busy={ busy }
					error={ deleteError }
					onCancel={ () => {
						setDeleting( null );
						setInUse( null );
					} }
					onConfirm={ remove }
				/>
			) }
		</section>
	);
}
