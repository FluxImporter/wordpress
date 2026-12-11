import { __, sprintf } from '@wordpress/i18n';

/** The statuses of a job that has not ended. */
export const UNFINISHED = [ 'created', 'running', 'paused' ];

/**
 * A job's status in words (EmDash's `STATUS_MESSAGES`), the same in every list.
 *
 * @param {string} status The job's status.
 * @return {string} The words.
 */
export function statusLabel( status ) {
	switch ( status ) {
		case 'created':
			return __( 'Waiting to start', 'flux-importer' );
		case 'running':
			return __( 'Running', 'flux-importer' );
		case 'paused':
			return __( 'Paused', 'flux-importer' );
		case 'completed':
			return __( 'Completed', 'flux-importer' );
		case 'cancelled':
			return __( 'Cancelled', 'flux-importer' );
		case 'failed':
			return __( 'Failed', 'flux-importer' );
		default:
			return status;
	}
}

/**
 * Who started a job.
 *
 * @param {string} origin `wizard`, `schedule`, `cli`, `api` or `agent`.
 * @return {string} The words.
 */
export function originLabel( origin ) {
	switch ( origin ) {
		case 'agent':
			return __( 'AI agent', 'flux-importer' );
		case 'wizard':
			return __( 'Wizard', 'flux-importer' );
		case 'schedule':
			return __( 'Schedule', 'flux-importer' );
		case 'cli':
			return __( 'WP-CLI', 'flux-importer' );
		default:
			return __( 'REST API', 'flux-importer' );
	}
}

/**
 * The job's name: its template's; "One-off import" for a run of a template the wizard didn't
 * save (`templateId` ''); or "Deleted template".
 *
 * @param {Object} job The job.
 * @return {string} The name.
 */
export function jobName( job ) {
	if ( job.templateName ) {
		return job.templateName;
	}
	return '' === job.templateId
		? __( 'One-off import', 'flux-importer' )
		: __( 'Deleted template', 'flux-importer' );
}

/**
 * A record row's action in words (EmDash's Preview: Create, Update, Unchanged, Failed,
 * Filtered; and what the missing phase does to a post the feed no longer lists).
 *
 * @param {Object} row The record row.
 * @return {string} The words.
 */
export function actionLabel( row ) {
	if ( 'failed' === row.status ) {
		return __( 'Failed', 'flux-importer' );
	}
	if ( 'filtered' === row.status ) {
		return __( 'Filtered', 'flux-importer' );
	}
	if ( 'conflict' === row.status ) {
		return __( 'Conflict', 'flux-importer' );
	}
	if ( 'locked' === row.status ) {
		return __( 'Locked', 'flux-importer' );
	}
	if ( 'unchanged' === row.status ) {
		return __( 'Unchanged', 'flux-importer' );
	}
	switch ( row.action ) {
		case 'trash':
			return __( 'Move to Trash', 'flux-importer' );
		case 'unpublish':
			return __( 'Unpublish', 'flux-importer' );
		case 'create':
			return __( 'Create', 'flux-importer' );
		case 'update':
			return __( 'Update', 'flux-importer' );
		case 'unchanged':
			return __( 'Unchanged', 'flux-importer' );
		default:
			return __( 'Other', 'flux-importer' );
	}
}

/**
 * A plan's field name in words where it has some: `publishedAt` is the Published date
 * (template-format.md §11.4). Other names are shown as the template writes them.
 *
 * @param {string} field The field.
 * @return {string} The words.
 */
export function fieldLabel( field ) {
	return 'publishedAt' === field
		? __( 'Published date', 'flux-importer' )
		: field;
}

/** Longer values are cut, with an ellipsis: the plan shows what changes, not whole documents. */
const MAX_SHOWN = 120;

/**
 * A field's value as the plan shows it: `empty` for nothing, lists joined, long text cut.
 *
 * @param {*} value The value.
 * @return {string} The text.
 */
export function shownValue( value ) {
	if ( null === value || undefined === value || '' === value ) {
		return __( 'empty', 'flux-importer' );
	}
	let text;
	if ( Array.isArray( value ) ) {
		text = value
			.map( ( v ) =>
				'object' === typeof v ? JSON.stringify( v ) : String( v )
			)
			.join( ', ' );
	} else if ( 'object' === typeof value ) {
		text = JSON.stringify( value );
	} else if ( 'boolean' === typeof value ) {
		text = value
			? __( 'yes', 'flux-importer' )
			: __( 'no', 'flux-importer' );
	} else {
		text = String( value );
	}
	return text.length > MAX_SHOWN
		? `${ text.slice( 0, MAX_SHOWN - 1 ) }…`
		: text;
}

/**
 * Why a job action was refused, in words; the server's message when there is no better one.
 *
 * @param {string} name The job's name.
 * @param {Object} e    apiFetch's error.
 * @return {string} The sentence.
 */
export function refusal( name, e ) {
	switch ( e?.code ) {
		case 'invalid_transition':
			return sprintf(
				/* translators: 1: the import's name, 2: its status, such as "Completed". */
				__(
					'%1$s is %2$s now. The list was read again.',
					'flux-importer'
				),
				name,
				statusLabel( e?.data?.jobStatus ?? '' ).toLowerCase()
			);
		case 'job_not_found':
			return sprintf(
				/* translators: %s: the import's name. */
				__( '%s was deleted elsewhere.', 'flux-importer' ),
				name
			);
		case 'job_in_progress':
			return __(
				'Another import of this template is waiting, running or paused. Finish or cancel it first.',
				'flux-importer'
			);
		case 'no_staged_file':
			return __(
				'The file from the last fetch is no longer stored. Fetch the source again, then run the import.',
				'flux-importer'
			);
		case 'log_cut_off':
			// Parity slice 12, fix round 1: the words say it whole; the name would only crowd them.
			return e.message;
		case 'template_changed':
			return __(
				'The template changed after this dry run. Run a new dry run to see what the import would do now.',
				'flux-importer'
			);
		default:
			return sprintf(
				/* translators: 1: the import's name, 2: why the action failed. */
				__( '%1$s: %2$s', 'flux-importer' ),
				name,
				e?.message || __( 'Something went wrong.', 'flux-importer' )
			);
	}
}
