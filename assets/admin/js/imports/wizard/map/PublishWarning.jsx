import { Button } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { useWizard } from '../context.js';
import {
	fromWordPress,
	publishGuarded,
	publishWarningShown,
	runsSaved,
	WORDPRESS_FILTER,
} from '../state.js';

/**
 * The WordPress publish warning (`connectors.md` §2.18.5, D43), in Options, for the data of a
 * `wordpress` source going into posts. The job publishes (the preset's status role maps each
 * post's status), so private, protected and draft posts at the source could be published here.
 * The wizard offers the guard: the filter `status = 'publish' and protected = false` and
 * `rules.missing: { action: "unpublish" }` (a draft on WordPress), recorded as inserted by the
 * wizard until the filter is edited. The warning shows while the job publishes without the guard,
 * unless the admin dismisses it for this template; the record and the dismissal are saved beside
 * the template.
 *
 * @return {?JSX.Element} The warning, the offer, or what the guard does; nothing for other data.
 */
export function PublishWarning() {
	const { state, dispatch } = useWizard();
	if ( ! fromWordPress( state ) ) {
		return null;
	}
	const guarded = publishGuarded( state );
	const inserted =
		null !== state.publishGuard.inserted &&
		state.template.source?.filter === state.publishGuard.inserted &&
		'unpublish' === state.template.rules?.missing?.action;
	const shown = publishWarningShown( state );
	if ( guarded ) {
		return (
			<p className="description flux-wizard-options__wide">
				{ __(
					'Only posts that are public at the source are imported, and a post that later turns private, protected or a draft is unpublished.',
					'flux-importer'
				) }
			</p>
		);
	}
	if ( ! shown && ! inserted ) {
		return null;
	}
	return (
		<div className="notice notice-warning inline flux-imports-notice flux-wizard-options__wide">
			{ shown ? (
				<p>
					{ __(
						'This job publishes WordPress posts. Posts that are private, protected or drafts at the source, now or later, can be published here. Use the wizard’s filter and unpublish rule, or keep publish off.',
						'flux-importer'
					) }
				</p>
			) : null }
			{ inserted && ! runsSaved( state ) ? (
				<p>
					{ __(
						'The unpublish rule runs only for a saved template: save this one as a template below.',
						'flux-importer'
					) }
				</p>
			) : null }
			<p className="flux-imports-field__row">
				{ inserted ? null : (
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
				{ shown ? (
					<Button
						variant="tertiary"
						size="small"
						onClick={ () =>
							dispatch( { type: 'publishWarningDismissed' } )
						}
					>
						{ __( 'Dismiss for this template', 'flux-importer' ) }
					</Button>
				) : null }
			</p>
			{ inserted ? null : (
				<p className="description">
					<code>{ WORDPRESS_FILTER }</code>
				</p>
			) }
		</div>
	);
}
