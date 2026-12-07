import { Button, Spinner } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import { LockIcon } from './icons.jsx';

/**
 * The states every tab shares (States.dc.html): empty, loading, failed to load,
 * forbidden, and the site locked by a site import or export. Built from WordPress
 * admin markup (`notice`, `wp-list-table`) so they look native in wp-admin.
 */

/**
 * Empty: the tab's own title and line, then at most one extra (a link, a checklist).
 *
 * @param {Object}      props
 * @param {string}      props.title    What is missing ("No imports yet").
 * @param {string}      props.text     What would fill it.
 * @param {JSX.Element} props.icon     A decorative icon.
 * @param {JSX.Element} props.children The extra, if any.
 * @return {JSX.Element} The empty state.
 */
export function EmptyState( { title, text, icon = null, children = null } ) {
	return (
		<div className="flux-imports-empty">
			{ icon }
			<h2 className="flux-imports-empty__title">{ title }</h2>
			{ text ? (
				<p className="flux-imports-empty__text">{ text }</p>
			) : null }
			{ children }
		</div>
	);
}

/**
 * Loading: the table's outline with placeholder rows, so the page keeps its shape.
 *
 * @param {Object} props
 * @param {string} props.label   What is loading ("Loading templates").
 * @param {number} props.rows    Placeholder rows.
 * @param {number} props.columns The loaded table's columns.
 * @return {JSX.Element} The placeholder.
 */
export function LoadingRows( { label, rows = 4, columns = 3 } ) {
	return (
		<div
			role="status"
			aria-label={ label }
			aria-busy="true"
			className="flux-imports-loading"
		>
			<table
				aria-hidden="true"
				className="wp-list-table widefat striped flux-imports-loading__table"
			>
				<tbody>
					{ Array.from( { length: rows }, ( _, row ) => (
						<tr key={ row }>
							{ Array.from(
								{ length: columns },
								( __unused, col ) => (
									<td key={ col }>
										<span className="flux-imports-skeleton" />
										{ 0 === col ? (
											<span className="flux-imports-skeleton is-short" />
										) : null }
									</td>
								)
							) }
						</tr>
					) ) }
				</tbody>
			</table>
		</div>
	);
}

/**
 * Why a list could not be read, without the server's own text: an HTTP error says its
 * status; an answer that is not a list (not JSON, such as a PHP error page, or JSON of
 * another shape) says so; only no answer at all says the server did not answer.
 *
 * @param {Object} error The rejection, normalised by `useList`.
 * @return {string} One sentence.
 */
function reason( error ) {
	const status = Number( error?.data?.status ?? 0 );
	if ( status > 0 ) {
		return sprintf(
			/* translators: %d: an HTTP status code such as 500. */
			__( 'The server answered HTTP %d.', 'flux-importer' ),
			status
		);
	}
	if ( 'invalid_answer' === error?.code || 'invalid_json' === error?.code ) {
		return __(
			'The server answered, but not with a list.',
			'flux-importer'
		);
	}
	return __( 'The server did not answer.', 'flux-importer' );
}

/**
 * Failed to load: what failed, why, that nothing is affected, and "Try again". A 403 is
 * not shown here: the page shows `Forbidden` instead.
 *
 * @param {Object}   props
 * @param {string}   props.title   What failed ("Imports could not be loaded.").
 * @param {Object}   props.error   The rejection.
 * @param {Function} props.onRetry Reads the list again.
 * @return {JSX.Element} The notice.
 */
export function LoadFailed( { title, error, onRetry } ) {
	return (
		<div
			role="alert"
			className="notice notice-error inline flux-imports-notice"
		>
			<p>
				<strong>{ title }</strong> { reason( error ) }{ ' ' }
				{ __( 'Your imports are not affected.', 'flux-importer' ) }
			</p>
			<p>
				<Button variant="secondary" onClick={ onRetry }>
					{ __( 'Try again', 'flux-importer' ) }
				</Button>
			</p>
		</div>
	);
}

/**
 * 403: replaces New import and the tabs.
 *
 * @return {JSX.Element} The forbidden state.
 */
export function Forbidden() {
	return (
		<EmptyState
			icon={ <LockIcon /> }
			title={ __( 'Only administrators can import.', 'flux-importer' ) }
			text={ __(
				'Ask an administrator of this site for access.',
				'flux-importer'
			) }
		/>
	);
}

/**
 * The site is locked: by a site import, when the whole home waits and polls until it
 * ends, or by an export, when only scheduled runs wait.
 *
 * @param {Object}            props
 * @param {'import'|'export'} props.kind What holds the lock.
 * @return {JSX.Element} The notice.
 */
export function SiteLocked( { kind } ) {
	if ( 'export' === kind ) {
		return (
			<div
				role="status"
				className="notice notice-warning inline flux-imports-notice"
			>
				<p>
					{ __(
						'The site is locked for an export. Scheduled runs wait until it ends.',
						'flux-importer'
					) }
				</p>
			</div>
		);
	}
	return (
		<div
			role="status"
			className="notice notice-info inline flux-imports-notice is-waiting"
		>
			<Spinner />
			<p>
				<strong>
					{ __( 'A site import is running.', 'flux-importer' ) }
				</strong>{ ' ' }
				{ __(
					'Imports, schedules and the wizard wait until it ends. This page updates by itself.',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
