import { Button, DropdownMenu, Modal } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { BookmarkIcon } from '../../ui/icons.jsx';
import { EmptyState } from '../../ui/states.jsx';
import { When } from '../../ui/When.jsx';
import { WIZARD_URL, wizardFor } from '../links.js';
import { TabContent, TabSummary } from '../TabContent.jsx';
import { deleteTemplate, exportTemplate, saveJson } from './api.js';
import { ImportTemplateDialog } from './ImportTemplateDialog.jsx';

/**
 * What a template writes, in words: the post type, the taxonomy, users, or nothing yet.
 *
 * @param {Object|null} target The template's `target`.
 * @return {string} The label.
 */
export function targetLabel( target ) {
	switch ( target?.entity ) {
		case 'post':
			return sprintf(
				/* translators: %s: a post type, such as "post" or "book". */
				__( 'Posts · %s', 'flux-importer' ),
				target.postType
			);
		case 'term':
			return sprintf(
				/* translators: %s: a taxonomy, such as "category". */
				__( 'Terms · %s', 'flux-importer' ),
				target.taxonomy
			);
		case 'user':
			return __( 'Users', 'flux-importer' );
		default:
			return __( 'No target yet', 'flux-importer' );
	}
}

/**
 * A stored time (`2026-12-01 16:31:00`, UTC) as ISO, which `When` reads.
 *
 * @param {string} at The time as the route gives it.
 * @return {string} The ISO time.
 */
const isoOf = ( at ) =>
	/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/.test( at )
		? `${ at.replace( ' ', 'T' ) }.000Z`
		: at;

/**
 * A row action's refusal in words (EmDash `TemplatesTab.tsx`), else the server's message.
 *
 * @param {Object}   t         The template.
 * @param {Object}   e         apiFetch's error.
 * @param {Object[]} schedules The schedules, as listed.
 * @return {string} The sentence.
 */
function refusal( t, e, schedules ) {
	switch ( e?.code ) {
		case 'template_in_use': {
			const ids = Array.isArray( e?.data?.scheduleIds )
				? e.data.scheduleIds
				: [];
			const names = ids
				.map( ( id ) => schedules.find( ( s ) => s.id === id )?.name )
				.filter( Boolean );
			return names.length === ids.length && names.length > 0
				? sprintf(
						/* translators: %s: one schedule's name, or several names, such as "Nightly, Hourly". */
						_n(
							'%s runs this template. Delete or change that schedule first.',
							'%s run this template. Delete or change those schedules first.',
							names.length,
							'flux-importer'
						),
						names.join( ', ' )
				  )
				: e.message;
		}
		case 'template_changed':
			return sprintf(
				/* translators: %s: the template's name. */
				__(
					'%s changed elsewhere. The list was read again; try again.',
					'flux-importer'
				),
				t.name
			);
		case 'template_not_found':
			return sprintf(
				/* translators: %s: the template's name. */
				__( '%s was deleted elsewhere.', 'flux-importer' ),
				t.name
			);
		default:
			return sprintf(
				/* translators: 1: the template's name, 2: why the action failed. */
				__( '%1$s: %2$s', 'flux-importer' ),
				t.name,
				e?.message || __( 'Something went wrong.', 'flux-importer' )
			);
	}
}

/**
 * Delete {name}: asked before the template goes; a refusal stays in the dialog.
 *
 * @param {Object}   props
 * @param {Object}   props.t         The template.
 * @param {boolean}  props.busy      Whether the delete is under way.
 * @param {?string}  props.error     Why the last try failed, if it did.
 * @param {Function} props.onCancel  Keeps it.
 * @param {Function} props.onConfirm Deletes it.
 * @return {JSX.Element} The dialog.
 */
function ConfirmDelete( { t, busy, error, onCancel, onConfirm } ) {
	return (
		<Modal
			title={ sprintf(
				/* translators: %s: the template's name. */
				__( 'Delete %s', 'flux-importer' ),
				t.name
			) }
			onRequestClose={ busy ? () => {} : onCancel }
			className="flux-admin flux-imports-dialog"
		>
			<div className="flux-imports-dialog__form">
				<p>
					{ sprintf(
						/* translators: %s: the template's name. */
						__(
							'Delete the template %s? Jobs made from it keep their copy.',
							'flux-importer'
						),
						t.name
					) }
				</p>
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
					{ /* aria-disabled, not disabled: the button keeps focus while the delete runs. */ }
					<Button
						variant="primary"
						isDestructive
						isBusy={ busy }
						aria-disabled={ busy }
						onClick={ onConfirm }
					>
						{ __( 'Delete template', 'flux-importer' ) }
					</Button>
				</div>
			</div>
		</Modal>
	);
}

/**
 * The templates' table (Templates.dc.html): Template, Target, Revision, Last change and the
 * row's menu. Narrow, wp-list-table stacks each row with its column names.
 *
 * @param {Object}   props
 * @param {Object[]} props.items    The templates.
 * @param {Function} props.onExport Downloads a template's file.
 * @param {Function} props.onDelete Asks to delete a template.
 * @return {JSX.Element} The table.
 */
function TemplatesTable( { items, onExport, onDelete } ) {
	const col = {
		template: __( 'Template', 'flux-importer' ),
		target: __( 'Target', 'flux-importer' ),
		revision: __( 'Revision', 'flux-importer' ),
		changed: __( 'Last change', 'flux-importer' ),
		actions: __( 'Actions', 'flux-importer' ),
	};
	return (
		<table className="wp-list-table widefat striped flux-imports-templates">
			<thead>
				<tr>
					<th scope="col" className="column-primary">
						{ col.template }
					</th>
					<th scope="col">{ col.target }</th>
					<th scope="col">{ col.revision }</th>
					<th scope="col">{ col.changed }</th>
					<th scope="col">
						<span className="screen-reader-text">
							{ col.actions }
						</span>
					</th>
				</tr>
			</thead>
			<tbody>
				{ items.map( ( t ) => (
					<tr key={ t.id } className="is-expanded">
						<td className="column-primary">
							<strong>{ t.name }</strong>
							{ t.needsRemap ? (
								<>
									{ ' ' }
									<span className="flux-imports-badge is-paused">
										{ __(
											'Needs re-mapping',
											'flux-importer'
										) }
									</span>
								</>
							) : null }
							<br />
							<span className="description">
								{ t.description ||
									__( 'No description', 'flux-importer' ) }
							</span>
							{ t.needsRemap ? (
								<span className="description flux-imports-note">
									{ __(
										"It can't run until its target and fields are mapped to WordPress.",
										'flux-importer'
									) }{ ' ' }
									<a href={ wizardFor( t.id ) }>
										{ __(
											'Re-map it in the wizard',
											'flux-importer'
										) }
									</a>
								</span>
							) : null }
						</td>
						<td data-colname={ col.target }>
							{ targetLabel( t.target ) }
						</td>
						<td data-colname={ col.revision }>
							{ formatNumber( t.revision ) }
						</td>
						<td data-colname={ col.changed }>
							<When iso={ isoOf( t.updatedAt ) } />
						</td>
						<td
							data-colname={ col.actions }
							className="flux-imports-templates__actions"
						>
							{ t.needsRemap ? null : (
								<a
									className="button button-secondary"
									href={ wizardFor( t.id ) }
									aria-label={ sprintf(
										/* translators: %s: the template's name. */
										__( 'Use %s', 'flux-importer' ),
										t.name
									) }
								>
									{ __( 'Use', 'flux-importer' ) }
								</a>
							) }
							<DropdownMenu
								popoverProps={ { className: 'flux-admin' } }
								toggleProps={ {
									'data-template-actions': t.id,
								} }
								icon="ellipsis"
								label={ sprintf(
									/* translators: %s: the template's name. */
									__( 'Actions for %s', 'flux-importer' ),
									t.name
								) }
								controls={ [
									{
										title: __( 'Export', 'flux-importer' ),
										onClick: () => onExport( t ),
									},
									{
										title: __( 'Delete', 'flux-importer' ),
										onClick: () => onDelete( t ),
									},
								] }
							/>
						</td>
					</tr>
				) ) }
			</tbody>
		</table>
	);
}

/**
 * Where focus goes when a dialog opened for `t` closes: its row's menu, or Import a template.
 *
 * @param {Object|null} t The template the dialog was for; null for the import.
 * @return {string} A selector.
 */
const returnTo = ( t ) =>
	t ? `[data-template-actions="${ t.id }"]` : '[data-template-import]';

/**
 * The Templates tab (Templates.dc.html; EmDash `home/templates/TemplatesTab.tsx`): Import a
 * template, the summary line, and each template with its target, revision and last change, Use
 * (the wizard, opened on it) and a menu to export or delete it. A template imported from EmDash
 * shows "Needs re-mapping" and links into the wizard, where its targets are chosen (Ruling 23).
 *
 * @param {Object} props
 * @param {Object} props.list      The templates, from `useList`.
 * @param {Object} props.schedules The schedules, from `useList`, to name the ones using a template.
 * @return {JSX.Element} The tab.
 */
export function TemplatesTab( { list, schedules = { items: [] } } ) {
	const [ importing, setImporting ] = useState( false );
	const [ deleting, setDeleting ] = useState( null );
	const [ working, setWorking ] = useState( null );
	const [ status, setStatus ] = useState( null );
	const [ failure, setFailure ] = useState( null );
	const [ deleteError, setDeleteError ] = useState( null );
	const [ focusAfter, setFocusAfter ] = useState( null );
	// One delete at a time, whatever the clicks; and the revision a `template_changed` gave, so a
	// retry works even when the list is not read again.
	const deletingNow = useRef( false );
	const changedTo = useRef( {} );
	const refresh = list.refresh ?? list.retry;

	useEffect( () => {
		if ( null === focusAfter ) {
			return;
		}
		const target = document.querySelector( focusAfter );
		if ( target ) {
			target.focus();
			setFocusAfter( null );
		}
	}, [ focusAfter, list.items ] );

	const n = list.total;
	const remap = list.items.filter( ( t ) => t.needsRemap ).length;
	// Shown with the empty state too: a first template can come from a file.
	const toolbar =
		'ready' === list.status || ( 'loading' === list.status && status );

	const onExport = async ( t ) => {
		setWorking( t.id );
		setStatus( null );
		setFailure( null );
		try {
			const { filename, file } = await exportTemplate( t.id );
			saveJson( file, filename );
			setStatus(
				sprintf(
					/* translators: %s: the template's name. */
					__( 'Exported %s.', 'flux-importer' ),
					t.name
				)
			);
		} catch ( e ) {
			setFailure( refusal( t, e, schedules.items ) );
			refresh();
		} finally {
			setWorking( null );
		}
	};

	const onConfirmDelete = async () => {
		if ( deletingNow.current ) {
			return;
		}
		deletingNow.current = true;
		// The row as the list last read it, at the newest revision known: the list's, or the one
		// a `template_changed` answer gave.
		const t = list.items.find( ( r ) => r.id === deleting.id ) ?? deleting;
		const revision = Math.max( t.revision, changedTo.current[ t.id ] ?? 0 );
		setWorking( t.id );
		setStatus( null );
		setFailure( null );
		// Cleared, so the same refusal is inserted, and announced, again.
		setDeleteError( null );
		try {
			await deleteTemplate( t.id, revision );
			setDeleteError( null );
			setDeleting( null );
			setStatus(
				sprintf(
					/* translators: %s: the template's name. */
					__( 'Deleted %s.', 'flux-importer' ),
					t.name
				)
			);
			setFocusAfter( '[data-template-import]' );
		} catch ( e ) {
			const why = refusal( t, e, schedules.items );
			if ( 'template_not_found' === e?.code ) {
				// Nothing is left to delete: close, and say so above the list.
				setDeleteError( null );
				setDeleting( null );
				setFailure( why );
				setFocusAfter( '[data-template-import]' );
			} else {
				if (
					'template_changed' === e?.code &&
					Number.isInteger( e?.data?.revision )
				) {
					changedTo.current[ t.id ] = e.data.revision;
				}
				setDeleteError( why );
			}
		} finally {
			deletingNow.current = false;
			setWorking( null );
			refresh();
		}
	};

	return (
		<>
			{ toolbar ? (
				<div className="flux-imports-toolbar">
					<Button
						variant="secondary"
						data-template-import
						onClick={ () => {
							setStatus( null );
							setFailure( null );
							setImporting( true );
						} }
					>
						{ __( 'Import a template', 'flux-importer' ) }
					</Button>
					{ status ? (
						<p
							role="status"
							className="flux-imports-toolbar__status"
						>
							{ status }
						</p>
					) : null }
				</div>
			) : null }
			{ failure ? (
				<div
					className="notice notice-error inline flux-imports-notice"
					role="alert"
				>
					<p>{ failure }</p>
				</div>
			) : null }
			<TabContent
				list={ list }
				loadingLabel={ __( 'Loading templates', 'flux-importer' ) }
				failedTitle={ __(
					'Templates could not be loaded.',
					'flux-importer'
				) }
				empty={
					<EmptyState
						icon={ <BookmarkIcon /> }
						title={ __( 'No templates yet', 'flux-importer' ) }
						text={ __(
							'Save one from the wizard: tick Save as template under Options in Map.',
							'flux-importer'
						) }
					>
						<Button variant="secondary" href={ WIZARD_URL }>
							{ __( 'Open the wizard', 'flux-importer' ) }
						</Button>
					</EmptyState>
				}
				summary={
					<TabSummary
						lead={ sprintf(
							/* translators: %s: a number of templates. */
							_n(
								'%s template',
								'%s templates',
								n,
								'flux-importer'
							),
							formatNumber( n )
						) }
						rest={ [
							remap > 0
								? sprintf(
										/* translators: %s: a number of templates. */
										_n(
											'%s needs re-mapping',
											'%s need re-mapping',
											remap,
											'flux-importer'
										),
										formatNumber( remap )
								  )
								: '',
							__(
								'saved mappings you can reuse or share',
								'flux-importer'
							),
						] }
					/>
				}
			>
				<TemplatesTable
					items={ list.items }
					onExport={ ( t ) => working !== t.id && onExport( t ) }
					onDelete={ ( t ) => {
						setDeleteError( null );
						setDeleting( t );
					} }
				/>
			</TabContent>
			{ importing ? (
				<ImportTemplateDialog
					onClose={ () => {
						setImporting( false );
						setFocusAfter( returnTo( null ) );
					} }
					onImported={ ( template ) => {
						setImporting( false );
						setFocusAfter( returnTo( null ) );
						setStatus(
							template.needsRemap
								? sprintf(
										/* translators: %s: the template's name. */
										__(
											'Imported %s. It needs re-mapping before it runs.',
											'flux-importer'
										),
										template.name
								  )
								: sprintf(
										/* translators: %s: the template's name. */
										__( 'Imported %s.', 'flux-importer' ),
										template.name
								  )
						);
						refresh();
					} }
				/>
			) : null }
			{ deleting ? (
				<ConfirmDelete
					t={ deleting }
					busy={ working === deleting.id }
					error={ deleteError }
					onCancel={ () => {
						setFocusAfter( returnTo( deleting ) );
						setDeleting( null );
					} }
					onConfirm={ onConfirmDelete }
				/>
			) : null }
		</>
	);
}
