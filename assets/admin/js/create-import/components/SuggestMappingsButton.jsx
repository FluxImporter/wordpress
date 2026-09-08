import { __ } from '@wordpress/i18n';

const SETTINGS_URL = 'admin.php?page=flux-importer-settings';

/**
 * The "Suggest mappings" trigger, with the reason it is off when AI is not set up.
 *
 * @param {Object}   props              Props.
 * @param {boolean}  props.aiConfigured Whether a provider and key are configured.
 * @param {boolean}  props.isLoading    Whether a suggestion is being fetched.
 * @param {Function} props.onClick      Invoked when the user asks for a suggestion.
 */
export function SuggestMappingsButton( { aiConfigured, isLoading, onClick } ) {
	const disabled = ! aiConfigured || isLoading;
	return (
		<div className="mt-3 flex flex-wrap items-center gap-3">
			<button
				type="button"
				disabled={ disabled }
				onClick={ onClick }
				className="rounded border border-blue-600 px-3 py-2 text-sm text-blue-700 hover:bg-blue-50 disabled:cursor-not-allowed disabled:opacity-50"
			>
				{ isLoading
					? __( 'Suggesting…', 'flux-importer' )
					: __( 'Suggest mappings', 'flux-importer' ) }
			</button>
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
		</div>
	);
}
