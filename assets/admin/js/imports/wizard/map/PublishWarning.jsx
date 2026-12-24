import { Button } from '@wordpress/components';
import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { PUBLISH_WARNING } from '../../publishWarning.js';
import { dismissPublishWarning } from '../api.js';
import { useWizard } from '../context.js';
import {
	fromWordPress,
	guardFilterOf,
	publishGuarded,
	publishWarningShown,
	runsSaved,
} from '../state.js';
import { baseOf } from './save.js';

/**
 * The WordPress publish warning (`connectors.md` §2.18.5, D43), in Options, for the data of a
 * `wordpress` source going into posts. The job publishes (the preset's status role maps each
 * post's status), so private, protected and draft posts at the source could be published here.
 * The wizard offers the guard: the filter `status = 'publish' and protected = false` (combined
 * with a filter already there) and `rules.missing: { action: "unpublish" }` (a draft on
 * WordPress), recorded as inserted by the wizard until the filter is edited. The warning shows
 * while the job publishes without the guard, unless the admin dismisses it for this template.
 *
 * The record and the dismissal are saved beside the template: with the template when the run
 * saves it, and a dismissal of a loaded template the run doesn't save at once, on its own. With no
 * template to keep it (a one-off run), there's nothing to dismiss.
 *
 * @return {?JSX.Element} The warning, the offer, or what the guard does; nothing for other data.
 */
export function PublishWarning() {
	const { state, dispatch } = useWizard();
	const [ problem, setProblem ] = useState( null );
	if ( ! fromWordPress( state ) ) {
		return null;
	}
	const guard = guardFilterOf( state );
	const guarded = publishGuarded( state );
	const inserted =
		null !== state.publishGuard.inserted &&
		state.template.source?.filter === state.publishGuard.inserted &&
		'unpublish' === state.template.rules?.missing?.action;
	const shown = publishWarningShown( state );
	// A filter that was already there, kept and combined with the guard.
	const combined =
		inserted && null !== guard && state.publishGuard.inserted !== guard ? (
			<p className="description">
				{ sprintf(
					/* translators: %s: the filter, such as (category = 'news') and status = 'publish'. */
					__(
						'Your filter was kept and combined with the guard: %s',
						'flux-importer'
					),
					state.publishGuard.inserted
				) }
			</p>
		) : null;
	if ( guarded ) {
		return (
			<div className="flux-wizard-options__wide">
				<p className="description">
					{ __(
						'Only posts that are public at the source are imported, and a post that later turns private, protected or a draft is unpublished.',
						'flux-importer'
					) }
				</p>
				{ combined }
			</div>
		);
	}
	if ( ! shown && ! inserted ) {
		return null;
	}
	// A template keeps the dismissal: the loaded one, or the one this run saves.
	const dismissable = null !== state.base || 'new' === state.save.kind;
	const dismiss = async () => {
		const { base } = state;
		// A loaded template the run won't update keeps the dismissal now, saved beside it (its
		// revision stays); one it updates (or re-maps) gets it with the update (`saveChoice`), and
		// a new one with its creation.
		if (
			null === base ||
			'update' === state.save.kind ||
			null !== state.remap
		) {
			dispatch( { type: 'publishWarningDismissed' } );
			return;
		}
		setProblem( null );
		try {
			const answer = await dismissPublishWarning(
				base.id,
				base.revision
			);
			dispatch( { type: 'publishWarningDismissed' } );
			dispatch( {
				type: 'templateRevised',
				base: baseOf( answer.template ),
			} );
		} catch ( error ) {
			// The warning stays, with why the dismissal wasn't kept.
			setProblem(
				error?.message ||
					__( 'The dismissal could not be saved.', 'flux-importer' )
			);
		}
	};
	return (
		<div className="notice notice-warning inline flux-imports-notice flux-wizard-options__wide">
			{ shown ? <p>{ PUBLISH_WARNING }</p> : null }
			{ inserted && ! runsSaved( state ) ? (
				<p>
					{ __(
						'The unpublish rule runs only for a saved template: save this one as a template below.',
						'flux-importer'
					) }
				</p>
			) : null }
			{ combined }
			{ problem ? <p>{ problem }</p> : null }
			<p className="flux-imports-field__row">
				{ inserted || null === guard ? null : (
					<Button
						variant="secondary"
						size="small"
						onClick={ () =>
							dispatch( { type: 'publishGuardInserted' } )
						}
					>
						{ __(
							'Add the filter and unpublish rule',
							'flux-importer'
						) }
					</Button>
				) }
				{ shown && dismissable ? (
					<Button variant="tertiary" size="small" onClick={ dismiss }>
						{ __( 'Dismiss for this template', 'flux-importer' ) }
					</Button>
				) : null }
			</p>
			{ inserted || null === guard ? null : (
				<p className="description">
					<code>{ guard }</code>
				</p>
			) }
		</div>
	);
}
