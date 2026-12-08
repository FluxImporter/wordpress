import { BaseControl, Button, Modal, TextControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { importTemplate } from './api.js';

/** The most bytes the browser sends: the server reads 2 MiB of JSON (EmDash `TEMPLATE_BODY_MAX_BYTES`). */
export const FILE_MAX_BYTES = 2 * 1024 * 1024;

/**
 * A refusal of the import in words: the server's message, with the template's problems after it.
 *
 * @param {Object} e apiFetch's error.
 * @return {string} The sentence.
 */
function refusal( e ) {
	const problems = Array.isArray( e?.data?.problems ) ? e.data.problems : [];
	const message =
		e?.message ||
		__( 'The template could not be imported.', 'flux-importer' );
	return [ message, ...problems ].join( ' ' );
}

/**
 * Reads a file's text: `File.text()` where the browser has it, else a FileReader.
 *
 * @param {File} file The chosen file.
 * @return {Promise<string>} Its text.
 */
function textOf( file ) {
	if ( 'function' === typeof file.text ) {
		return file.text();
	}
	return new Promise( ( resolve, reject ) => {
		const reader = new window.FileReader();
		reader.onload = () => resolve( String( reader.result ) );
		reader.onerror = () => reject( reader.error );
		reader.readAsText( file );
	} );
}

/**
 * Import a template (EmDash `ImportTemplateDialog.tsx`, without its re-map step): the file,
 * checked in the browser for size and JSON before any request, and an optional new name. A
 * template made on another platform is saved waiting to be re-mapped (spec T5).
 *
 * @param {Object}   props
 * @param {Function} props.onClose    Closes the dialog without importing.
 * @param {Function} props.onImported Gets the saved template once imported.
 * @return {JSX.Element} The dialog.
 */
export function ImportTemplateDialog( { onClose, onImported } ) {
	const fileRef = useRef( null );
	const nameRef = useRef( null );
	const errorRef = useRef( null );
	const [ file, setFile ] = useState( undefined );
	const [ fileName, setFileName ] = useState( null );
	const [ fileProblem, setFileProblem ] = useState( null );
	const [ name, setName ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ error, setError ] = useState( null );
	const pick = useRef( 0 );

	// After a refusal, focus goes to the name field for a name problem, else to the refusal: the
	// Import button it was on is disabled while the request runs, which drops focus.
	useEffect( () => {
		if ( busy || null === error ) {
			return;
		}
		if ( 'name_taken' === error.code || 'invalid_name' === error.code ) {
			nameRef.current?.focus();
		} else {
			errorRef.current?.focus();
		}
	}, [ busy, error ] );

	const choose = async ( chosen ) => {
		const mine = ++pick.current;
		setFile( undefined );
		setFileProblem( null );
		setError( null );
		setFileName( chosen?.name ?? null );
		if ( ! chosen ) {
			return;
		}
		if ( chosen.size > FILE_MAX_BYTES ) {
			setFileProblem(
				__(
					'This file is over 2 MiB, too large for a template.',
					'flux-importer'
				)
			);
			return;
		}
		try {
			const parsed = JSON.parse( await textOf( chosen ) );
			if ( mine === pick.current ) {
				setFile( parsed );
			}
		} catch {
			if ( mine === pick.current ) {
				setFileProblem(
					__( 'This file is not JSON.', 'flux-importer' )
				);
			}
		}
	};

	const submit = async () => {
		setBusy( true );
		setError( null );
		try {
			const answer = await importTemplate( {
				file,
				...( '' === name.trim() ? {} : { name: name.trim() } ),
			} );
			onImported( answer.template );
		} catch ( e ) {
			setError( e ?? {} );
		} finally {
			setBusy( false );
		}
	};

	const nameError =
		'name_taken' === error?.code || 'invalid_name' === error?.code;

	return (
		<Modal
			title={ __( 'Import a template', 'flux-importer' ) }
			onRequestClose={ busy ? () => {} : onClose }
			className="flux-admin flux-imports-dialog"
		>
			<div className="flux-imports-dialog__form">
				<p>
					{ __(
						'Choose a template file that was exported from Flux Importer, on WordPress or EmDash.',
						'flux-importer'
					) }
				</p>
				<BaseControl
					id="flux-imports-template-file"
					__nextHasNoMarginBottom
					label={
						<span id="flux-imports-template-file-label">
							{ __( 'Template file (.json)', 'flux-importer' ) }
						</span>
					}
				>
					<input
						ref={ fileRef }
						id="flux-imports-template-file"
						type="file"
						accept=".json,application/json"
						className="screen-reader-text"
						tabIndex={ -1 }
						aria-hidden="true"
						disabled={ busy }
						onChange={ ( e ) => {
							choose( e.target.files?.[ 0 ] );
							// A file input fires change only when its selection changes: cleared,
							// the same file, fixed on disk, can be chosen again.
							e.target.value = '';
						} }
					/>
					<div className="flux-imports-dialog__file">
						<Button
							variant="secondary"
							disabled={ busy }
							aria-describedby="flux-imports-template-file-label"
							onClick={ () => fileRef.current?.click() }
						>
							{ __( 'Choose a file', 'flux-importer' ) }
						</Button>
						{ null === fileName ? null : (
							<span>
								{ sprintf(
									/* translators: %s: the chosen file's name. */
									__( 'Chosen file: %s', 'flux-importer' ),
									fileName
								) }
							</span>
						) }
					</div>
					{ null === fileProblem ? null : (
						<p role="alert" className="flux-imports-dialog__error">
							{ fileProblem }
						</p>
					) }
				</BaseControl>
				<div className={ nameError ? 'has-error' : undefined }>
					<TextControl
						ref={ nameRef }
						__next40pxDefaultSize
						__nextHasNoMarginBottom
						label={ __( 'New name (optional)', 'flux-importer' ) }
						value={ name }
						disabled={ busy }
						aria-invalid={ nameError || undefined }
						onChange={ ( value ) => {
							setName( value );
							if ( nameError ) {
								setError( null );
							}
						} }
					/>
				</div>
				{ null === error ? null : (
					<div
						ref={ errorRef }
						tabIndex={ -1 }
						className="notice notice-error inline flux-imports-notice"
						role="alert"
					>
						<p>{ refusal( error ) }</p>
					</div>
				) }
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
						isBusy={ busy }
						disabled={ undefined === file || busy }
						onClick={ submit }
					>
						{ __( 'Import', 'flux-importer' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}
