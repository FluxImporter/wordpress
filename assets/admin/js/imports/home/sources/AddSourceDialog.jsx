import {
	Button,
	Modal,
	Notice,
	SelectControl,
	TextControl,
} from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { createSource, listCredentials } from './api.js';

/** `sources/create`'s longest name. */
const NAME_MAX = 100;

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
 * Add a source (EmDash `home/sources/SourceDialog.tsx`, URL kind): a name, an address and,
 * optionally, a header credential to send. Credentials are only chosen here; they are added
 * through `PUT credentials/{name}` until the wizard (Task 15) brings their dialog.
 *
 * @param {Object}   props
 * @param {Function} props.onClose Closes the dialog.
 * @param {Function} props.onSaved Called with the saved row.
 * @return {JSX.Element} The dialog.
 */
export function AddSourceDialog( { onClose, onSaved } ) {
	const [ name, setName ] = useState( '' );
	const [ url, setUrl ] = useState( '' );
	const [ credential, setCredential ] = useState( '' );
	const [ credentials, setCredentials ] = useState( [] );
	const [ credentialsError, setCredentialsError ] = useState( null );
	const [ saving, setSaving ] = useState( false );
	const [ error, setError ] = useState( null );
	// Set at once, unlike `saving`: two submits in one tick both see `saving` still false.
	const sending = useRef( false );

	useEffect( () => {
		let live = true;
		listCredentials().then(
			( { items } ) => {
				if ( live ) {
					setCredentials(
						items.filter( ( c ) => 'header' === c.kind )
					);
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

	const filled = '' !== name.trim() && '' !== url.trim();

	// Save stays enabled while saving, so focus stays in the dialog; a second press is ignored.
	const save = async ( event ) => {
		event.preventDefault();
		if ( ! filled || sending.current ) {
			return;
		}
		sending.current = true;
		setSaving( true );
		setError( null );
		try {
			const row = await createSource( {
				name,
				url: url.trim(),
				...( '' === credential ? {} : { credential } ),
			} );
			onSaved( row );
		} catch ( e ) {
			sending.current = false;
			setError( failure( e ) );
			setSaving( false );
		}
	};

	return (
		<Modal
			title={ __( 'Add a source', 'flux-importer' ) }
			onRequestClose={ onClose }
			className="flux-imports-dialog"
		>
			<form onSubmit={ save } className="flux-imports-dialog__form">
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
				{ credentialsError ? (
					<Notice status="warning" isDismissible={ false }>
						{ credentialsError }
					</Notice>
				) : null }
				<TextControl
					__nextHasNoMarginBottom
					label={ __( 'Name', 'flux-importer' ) }
					value={ name }
					maxLength={ NAME_MAX }
					onChange={ setName }
				/>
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
					value={ credential }
					onChange={ setCredential }
					options={ [
						{
							value: '',
							label: __( 'No credential', 'flux-importer' ),
						},
						...credentials.map( ( c ) => ( {
							value: c.name,
							label: sprintf(
								/* translators: 1: a credential's name, 2: the header it is sent in. */
								__( '%1$s (%2$s)', 'flux-importer' ),
								c.name,
								c.header
							),
						} ) ),
					] }
				/>
				<div className="flux-imports-dialog__actions">
					<Button variant="tertiary" onClick={ onClose }>
						{ __( 'Close', 'flux-importer' ) }
					</Button>
					<Button
						variant="primary"
						type="submit"
						isBusy={ saving }
						disabled={ ! filled }
					>
						{ __( 'Save', 'flux-importer' ) }
					</Button>
				</div>
			</form>
		</Modal>
	);
}
