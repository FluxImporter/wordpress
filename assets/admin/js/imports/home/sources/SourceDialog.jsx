import {
	Button,
	Modal,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	createSource,
	deleteCredential,
	listCredentials,
	listSources,
	runSetup,
	setSecret,
	updateSource,
} from './api.js';
import { credentialsOf, isUrlKind, URL_KIND } from './display.js';
import { isOAuth, oauthUse, profileOf } from './oauth.js';
import {
	fieldOfMessage,
	initialValues,
	isSecret,
	providerReady,
	providerSave,
	ProviderFields,
} from './ProviderFields.jsx';

/** `sources/create`'s longest name. */
const NAME_MAX = 100;

/**
 * A URL source's credential as its select lists it: the name, and the header it is sent in or
 * how it signs in.
 *
 * @param {Object} c A saved credential.
 * @return {string} The label.
 */
function urlCredentialLabel( c ) {
	if ( isOAuth( c ) ) {
		return sprintf(
			/* translators: 1: a credential's name, 2: how it signs in. */
			__( '%1$s (%2$s)', 'flux-importer' ),
			c.name,
			oauthUse( c )
		);
	}
	if ( ! c.header ) {
		return c.name;
	}
	return sprintf(
		/* translators: 1: a credential's name, 2: the header it is sent in. */
		__( '%1$s (%2$s)', 'flux-importer' ),
		c.name,
		c.header
	);
}

/**
 * Whether a URL source can send a credential: a header, or an OAuth token as a Bearer header
 * from a generic credential or a Google sign-in (`SourcesEndpoint`).
 *
 * @param {Object} c A saved credential.
 * @return {boolean} Whether it can be chosen.
 */
const urlCredential = ( c ) =>
	'header' === c.kind ||
	( 'oauth2-client' === c.kind && 'generic' === profileOf( c ) ) ||
	( 'oauth2-code' === c.kind &&
		[ 'generic', 'google' ].includes( profileOf( c ) ) );

/** A setup's value in Kind, before its id: kinds never contain a colon. */
const SETUP = 'setup:';

/**
 * Why a save failed, in words: EmDash's name clash wording, else the server's message.
 *
 * @param {Object} error apiFetch's error.
 * @return {string} The message.
 */
function failure( error ) {
	if ( 'name_taken' === error?.code ) {
		return __( 'A source with this name already exists.', 'flux-importer' );
	}
	return (
		error?.message ||
		__( 'The source could not be saved.', 'flux-importer' )
	);
}

/**
 * JSON with each object's keys sorted, to compare two configs.
 *
 * @param {*} value The value.
 * @return {string} The JSON.
 */
export function canonicalJson( value ) {
	const sorted = ( v ) => {
		if ( Array.isArray( v ) ) {
			return v.map( sorted );
		}
		if ( null !== v && 'object' === typeof v ) {
			return Object.fromEntries(
				Object.keys( v )
					.sort()
					.map( ( k ) => [ k, sorted( v[ k ] ) ] )
			);
		}
		return v;
	};
	return JSON.stringify( sorted( value ?? null ) );
}

/**
 * Whether a provider source's new `config` moves its schedules' source pin, as `Scheduler::sourcePin`
 * and the update route do (EmDash `providerPinChanged`): the pin leaves out the keys a fetch pinned,
 * and a pinned key stays pinned only while the new config keeps its value. So forgetting a pinned
 * key (SFTP's host key) pauses no schedule.
 *
 * @param {Object} row    The source: `config` and `pinnedKeys`.
 * @param {Object} config The new config.
 * @return {boolean} Whether the schedules' source pin moves.
 */
export function providerPinChanged( row, config ) {
	const stored = row.config ?? {};
	const pinned = row.pinnedKeys ?? [];
	const without = ( c, keys ) =>
		canonicalJson(
			Object.fromEntries(
				Object.entries( c ).filter( ( [ k ] ) => ! keys.includes( k ) )
			)
		);
	const kept = pinned.filter(
		( k ) =>
			Object.hasOwn( config, k ) &&
			canonicalJson( config[ k ] ) === canonicalJson( stored[ k ] )
	);
	return without( stored, pinned ) !== without( config, kept );
}

/**
 * Add a source (no `source`) or edit one (EmDash `home/sources/SourceDialog.tsx`). A URL source
 * has a name, an address and, optionally, a header credential to send. When `sources/kinds`
 * lists kinds with a form, Add offers them in Kind, and a provider's source is added and edited
 * through its form (`ProviderFields`): its secrets are saved first as `secret` credentials and
 * named in `config.credentials`, and credentials this save made are deleted again when the server
 * refuses the source. The server checks the config with the provider's `parseConfig`; a message
 * that names a field shows next to it.
 *
 * An edit sends only what changed. Changing where a source reads from pauses the schedules that
 * read it until they are resumed (spec C13), so the dialog names them first.
 *
 * A setup (`flux_importer/source_setups`) is listed in Kind after the kinds, for a new source
 * only. Its form's values, secrets as typed, go to its own endpoint with the name, which saves
 * the source; its error's code and message show next to the fields.
 *
 * @param {Object}        props
 * @param {Object}        [props.source]    The source to edit; none to add one.
 * @param {Object[]|null} props.kinds       `sources/kinds`, or null while unknown.
 * @param {Object[]}      [props.setups]    The add-ons' setups, from `sources/kinds`.
 * @param {Object[]}      [props.schedules] The schedules, to name those that read the source.
 * @param {Function}      props.onClose     Closes the dialog.
 * @param {Function}      props.onSaved     Called with the saved row, and a setup's message.
 * @return {JSX.Element} The dialog.
 */
export function SourceDialog( {
	source,
	kinds,
	setups = [],
	schedules = [],
	onClose,
	onSaved,
} ) {
	const [ kind, setKind ] = useState(
		undefined === source || isUrlKind( source.kind )
			? URL_KIND
			: source.kind
	);
	const [ entered, setValues ] = useState( null );
	const [ name, setName ] = useState( source?.name ?? '' );
	const [ url, setUrl ] = useState( source?.url ?? '' );
	const [ credential, setCredential ] = useState( source?.credential ?? '' );
	const [ credentials, setCredentials ] = useState( [] );
	const [ credentialsError, setCredentialsError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	const [ fieldErrors, setFieldErrors ] = useState( {} );
	// Set at once, unlike `saving`: two submits in one tick both see `saving` still false.
	const sending = useRef( false );
	const formRef = useRef( null );

	// A refusal shows at the top of the form: bring the form's top into view in a dialog scrolled
	// down to Save. Only the form's own ref, so it holds whatever markup the notice has.
	useEffect( () => {
		if ( error ) {
			formRef.current?.scrollIntoView?.( { block: 'start' } );
		}
	}, [ error ] );

	useEffect( () => {
		let live = true;
		listCredentials().then(
			( { items } ) => {
				if ( live ) {
					setCredentials( items );
				}
			},
			( e ) => {
				if ( live ) {
					setCredentialsError(
						sprintf(
							/* translators: %s: why the request failed. */
							__(
								'The credentials could not be loaded, so none can be chosen: %s',
								'flux-importer'
							),
							e?.message ||
								__( 'the request failed.', 'flux-importer' )
						)
					);
				}
			}
		);
		return () => {
			live = false;
		};
	}, [] );

	/** The kinds a source can be added as: those whose provider has a form. */
	const formKinds = ( kinds ?? [] ).filter( ( k ) => null !== k.form );
	const setup = source
		? null
		: setups.find( ( s ) => SETUP + s.id === kind ) ?? null;
	const form =
		URL_KIND === kind
			? null
			: setup?.form ??
			  formKinds.find( ( k ) => k.kind === kind )?.form ??
			  null;
	const stored = source?.config;
	const values =
		entered ?? ( null === form ? null : initialValues( form, stored ) );
	const trimmedName = name.trim();
	const trimmedUrl = url.trim();

	// What a provider's save would send, from the lists already read; the save reads them again.
	const plan =
		null === form || null === values || null !== setup
			? null
			: providerSave( form, values, {
					sourceName: trimmedName,
					...( source ? { source } : {} ),
					credentials,
					sources: [],
			  } );
	const edit = {};
	if ( source ) {
		if ( trimmedName !== source.name ) {
			edit.name = trimmedName;
		}
		if ( null === plan ) {
			if ( trimmedUrl !== ( source.url ?? '' ) ) {
				edit.url = trimmedUrl;
			}
			if ( ( credential || null ) !== ( source.credential ?? null ) ) {
				edit.credential = credential || null;
			}
		} else if ( canonicalJson( plan.config ) !== canonicalJson( stored ) ) {
			edit.config = plan.config;
		}
	}
	// What a schedule pins (`Scheduler::sourcePin`): a URL source's address and credential, a provider's
	// config without the keys a fetch pinned. A secret replaced in place keeps the config, so it pauses
	// nothing, and neither does forgetting a pinned key.
	const moving =
		source &&
		( 'url' in edit ||
			'credential' in edit ||
			( 'config' in edit && providerPinChanged( source, edit.config ) ) );
	const reading = moving
		? schedules.filter( ( s ) => s.sourceId === source.id && s.enabled )
		: [];
	const filled =
		null === form
			? URL_KIND === kind && '' !== trimmedUrl
			: null !== values && providerReady( form, values, stored );
	const changed =
		Object.keys( edit ).length > 0 || ( plan?.writes.length ?? 0 ) > 0;
	const ready = '' !== trimmedName && filled && ( ! source || changed );

	/**
	 * A provider's source: saves its secrets, then the source, with the lists read again now.
	 * Credentials this save made are deleted again (best effort) when a step fails.
	 *
	 * @return {Promise<Object>} The saved row.
	 */
	/**
	 * Deletes, best effort, the credentials of the secrets this edit removed, once the source no
	 * longer names them, unless another source names them too.
	 *
	 * @param {Object[]} sources The saved sources, read before the save.
	 */
	const forgetRemoved = async ( sources ) => {
		const names = form.fields
			.filter(
				( f ) => isSecret( f ) && values.cleared.includes( f.name )
			)
			.map( ( f ) => stored?.credentials?.[ f.name ] )
			.filter( ( held ) => 'string' === typeof held )
			.filter(
				( held ) =>
					! sources.some(
						( s ) =>
							s.id !== source.id &&
							credentialsOf( s ).includes( held )
					)
			);
		await Promise.allSettled(
			names.map( ( held ) => deleteCredential( held ) )
		);
	};

	const saveProvider = async () => {
		const [ fresh, all ] = await Promise.all( [
			listCredentials(),
			listSources(),
		] );
		const { config, writes } = providerSave( form, values, {
			sourceName: trimmedName,
			...( source ? { source } : {} ),
			credentials: fresh.items,
			sources: all.items,
		} );
		const made = [];
		try {
			for ( const w of writes ) {
				await setSecret( w.name, w.value );
				if ( w.created ) {
					made.push( w );
				}
			}
			if ( ! source ) {
				return await createSource( {
					name: trimmedName,
					kind,
					config,
				} );
			}
			const body = {
				...( trimmedName === source.name ? {} : { name: trimmedName } ),
				...( canonicalJson( config ) === canonicalJson( source.config )
					? {}
					: { config } ),
			};
			// Only a secret replaced in place: the source itself is unchanged.
			if ( 0 === Object.keys( body ).length ) {
				return source;
			}
			const row = await updateSource( source.id, body );
			await forgetRemoved( all.items );
			return row;
		} catch ( e ) {
			await Promise.allSettled(
				made.map( ( w ) => deleteCredential( w.name ) )
			);
			throw e;
		}
	};

	/**
	 * A setup: its endpoint saves the source from the name and the values, secrets as typed.
	 *
	 * @return {Promise<Object>} `{source, message?}`.
	 */
	const saveSetup = () => {
		const { config } = providerSave(
			form,
			{ ...values, secrets: {} },
			{ sourceName: trimmedName, credentials: [], sources: [] }
		);
		return runSetup( setup.endpoint, {
			name: trimmedName,
			values: { ...config, ...values.secrets },
		} );
	};

	// Save stays enabled while saving, so focus stays in the dialog; a second press is ignored.
	const save = async ( event ) => {
		event.preventDefault();
		if ( ! ready || sending.current ) {
			return;
		}
		sending.current = true;
		setSaving( true );
		setError( null );
		setFieldErrors( {} );
		try {
			let row;
			if ( null !== setup ) {
				const answer = await saveSetup();
				onSaved( answer.source, answer.message );
				return;
			}
			if ( null !== form ) {
				row = await saveProvider();
			} else if ( source ) {
				row = await updateSource( source.id, edit );
			} else {
				row = await createSource( {
					name: trimmedName,
					url: trimmedUrl,
					...( '' === credential ? {} : { credential } ),
				} );
			}
			onSaved( row );
		} catch ( e ) {
			sending.current = false;
			const field =
				null === form || 'name_taken' === e?.code
					? null
					: fieldOfMessage( form, e?.message );
			// A setup's error names its code too (Flux Relay's `UNAUTHORIZED`).
			const said =
				null !== setup &&
				e?.code &&
				e?.message &&
				'name_taken' !== e.code
					? sprintf(
							/* translators: 1: why the setup failed, 2: its error code. */
							__( '%1$s (%2$s)', 'flux-importer' ),
							e.message,
							e.code
					  )
					: failure( e );
			if ( null === field ) {
				setError( said );
			} else {
				setFieldErrors( { [ field ]: said } );
			}
			setSaving( false );
		}
	};

	// What a URL source can send: a header, or an OAuth token as `Authorization: Bearer` (not
	// Shopify's, which goes in its own header).
	const headers = credentials.filter( urlCredential );
	if (
		source?.credential &&
		! headers.some( ( c ) => c.name === source.credential )
	) {
		headers.push( { name: source.credential, header: '' } );
	}

	return (
		<Modal
			title={
				source
					? sprintf(
							/* translators: %s: the source's name. */
							__( 'Edit %s', 'flux-importer' ),
							source.name
					  )
					: __( 'Add a source', 'flux-importer' )
			}
			onRequestClose={ onClose }
			className={
				null === form
					? 'flux-admin flux-imports-dialog'
					: 'flux-admin flux-imports-dialog flux-imports-dialog--wide'
			}
		>
			<form
				ref={ formRef }
				onSubmit={ save }
				className="flux-imports-dialog__form"
			>
				<p>
					{ __(
						'A source is where the site fetches its data from.',
						'flux-importer'
					) }
				</p>
				{ error ? (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) : null }
				{ credentialsError && null === form ? (
					<Notice status="warning" isDismissible={ false }>
						{ credentialsError }
					</Notice>
				) : null }
				{ ! source && formKinds.length + setups.length > 0 ? (
					<SelectControl
						__nextHasNoMarginBottom
						label={ __( 'Kind', 'flux-importer' ) }
						value={ kind }
						onChange={ ( v ) => {
							if ( v !== kind ) {
								setKind( v );
								setValues( null );
								setFieldErrors( {} );
								setError( null );
							}
						} }
						options={ [
							{
								value: URL_KIND,
								label: __( 'URL', 'flux-importer' ),
							},
							...formKinds.map( ( k ) => ( {
								value: k.kind,
								label: k.label,
							} ) ),
							...setups.map( ( k ) => ( {
								value: SETUP + k.id,
								label: k.label,
							} ) ),
						] }
					/>
				) : null }
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Name', 'flux-importer' ) }
					value={ name }
					maxLength={ NAME_MAX }
					onChange={ setName }
				/>
				{ null !== form && null !== values ? (
					<ProviderFields
						form={ form }
						kind={ kind }
						values={ values }
						stored={ stored }
						errors={ fieldErrors }
						credentials={ credentials }
						onChange={ ( v ) => {
							setValues( v );
							setFieldErrors( {} );
						} }
					/>
				) : (
					<>
						<TextControl
							__nextHasNoMarginBottom
							label={ __( 'Address', 'flux-importer' ) }
							type="url"
							value={ url }
							placeholder="https://"
							onChange={ setUrl }
						/>
						<SelectControl
							__nextHasNoMarginBottom
							label={ __( 'Credential', 'flux-importer' ) }
							help={ __(
								'A header sent with each fetch, such as an API key, or an OAuth token. Add one under Credentials, below the sources.',
								'flux-importer'
							) }
							value={ credential }
							onChange={ setCredential }
							options={ [
								{
									value: '',
									label: __(
										'No credential',
										'flux-importer'
									),
								},
								...headers.map( ( c ) => ( {
									value: c.name,
									label: urlCredentialLabel( c ),
								} ) ),
							] }
						/>
					</>
				) }
				{ reading.length > 0 ? (
					<Notice status="warning" isDismissible={ false }>
						{ sprintf(
							/* translators: 1: a number of schedules, 2: their names. */
							_n(
								'%1$s schedule reads this source: %2$s. Saving this change pauses it until you resume it on the Schedules tab.',
								'%1$s schedules read this source: %2$s. Saving this change pauses them until you resume them on the Schedules tab.',
								reading.length,
								'flux-importer'
							),
							reading.length,
							reading.map( ( s ) => s.name ).join( ', ' )
						) }
					</Notice>
				) : null }
				<div className="flux-imports-dialog__actions">
					<Button variant="tertiary" onClick={ onClose }>
						{ __( 'Close', 'flux-importer' ) }
					</Button>
					<Button
						variant="primary"
						type="submit"
						isBusy={ saving }
						disabled={ ! ready }
					>
						{ __( 'Save', 'flux-importer' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}
