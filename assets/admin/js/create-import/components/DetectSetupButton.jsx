import { __ } from '@wordpress/i18n';

const SETTINGS_URL = 'admin.php?page=flux-importer-settings';

/**
 * The "Detect setup" trigger, with the reason it is off when AI or the source isn't ready.
 *
 * @param {Object}   props              Props.
 * @param {boolean}  props.aiConfigured Whether a provider and key are configured.
 * @param {boolean}  props.isLoading    Whether detection is in progress.
 * @param {boolean}  props.isReady      Whether the source is configured enough to sample.
 * @param {Function} props.onClick      Invoked when the user asks for a detection.
 */
export function DetectSetupButton( {
	aiConfigured,
	isLoading,
	isReady,
	onClick,
} ) {
	const disabled = ! aiConfigured || ! isReady || isLoading;
	return (
		<div className="mt-3 flex flex-wrap items-center gap-3">
			<button
				type="button"
				disabled={ disabled }
				onClick={ onClick }
				className="rounded border border-blue-600 px-3 py-2 text-sm text-blue-700 hover:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50"
			>
				{ isLoading
					? __( 'Detecting…', 'flux-importer' )
					: __( 'Detect setup', 'flux-importer' ) }
			</button>
			{ /* AI hint wins ties: a source can't be "configured" out of AI being off. */ }
			{ ! aiConfigured && (
				<span className="text-sm text-gray-600">
					{ __(
						'Connect a provider under Settings to get suggestions.',
						'flux-importer'
					) }{ ' ' }
					<a
						href={ SETTINGS_URL }
						className="text-blue-700 underline"
					>
						{ __( 'Open Settings → AI', 'flux-importer' ) }
					</a>
				</span>
			) }
			{ aiConfigured && ! isReady && (
				<span className="text-sm text-gray-600">
					{ __( 'Configure the source first.', 'flux-importer' ) }
				</span>
			) }
		</div>
	);
}
