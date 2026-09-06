import { __, sprintf } from '@wordpress/i18n';

/**
 * Gate shown for a draft importer. Publishing is a precondition for running: the create endpoint
 * forces status draft and prepare requires published.
 *
 * @param {Object}   props                  Props.
 * @param {Function} props.onPublish        Invoked when the user publishes.
 * @param {boolean}  props.isPublishing     Whether a publish request is in flight.
 * @param {string[]} props.validationErrors Reasons the importer cannot be published.
 * @param {Object}   props.error            Normalized error, or null.
 */
export function PublishGate( {
	onPublish,
	isPublishing,
	validationErrors,
	error,
} ) {
	const hasReasons =
		Array.isArray( validationErrors ) && validationErrors.length > 0;

	return (
		<div className="rounded-lg border border-gray-200 bg-white p-6">
			<div
				role="alert"
				className="rounded border border-yellow-200 bg-yellow-50 p-4 text-yellow-700"
			>
				<p className="font-medium">
					{ __( 'This importer is a draft.', 'flux-importer' ) }
				</p>
				<p className="mt-1 text-sm">
					{ __(
						'Publish it before running an import.',
						'flux-importer'
					) }
				</p>
			</div>

			{ error && ! hasReasons && (
				<p className="mt-4 text-sm text-red-700">
					{ sprintf(
						/* translators: %s: error message from the server. */
						__( 'Could not publish: %s', 'flux-importer' ),
						error.message
					) }
				</p>
			) }

			{ hasReasons && (
				<div className="mt-4">
					<p className="text-sm font-medium text-red-700">
						{ __(
							'Fix these before publishing:',
							'flux-importer'
						) }
					</p>
					<ul className="mt-2 list-inside list-disc text-sm text-red-700">
						{ validationErrors.map( ( reason ) => (
							<li key={ reason }>{ reason }</li>
						) ) }
					</ul>
				</div>
			) }

			<button
				type="button"
				onClick={ onPublish }
				disabled={ isPublishing }
				className="mt-4 rounded bg-blue-600 px-4 py-2 text-white hover:bg-blue-700 disabled:opacity-50"
			>
				{ isPublishing
					? __( 'Publishing…', 'flux-importer' )
					: __( 'Publish', 'flux-importer' ) }
			</button>
		</div>
	);
}
