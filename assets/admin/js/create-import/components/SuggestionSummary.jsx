import { __, _n, sprintf } from '@wordpress/i18n';

const HIGH = 0.75;
const MEDIUM = 0.4;

function chipFor( confidence ) {
	const percent = Math.round( confidence * 100 );
	if ( confidence >= HIGH ) {
		return {
			text: sprintf(
				/* translators: %1$d: percentage. */
				__( 'High confidence (%1$d%%)', 'flux-importer' ),
				percent
			),
			className: 'bg-green-50 text-green-700',
		};
	}
	if ( confidence >= MEDIUM ) {
		return {
			text: sprintf(
				/* translators: %1$d: percentage. */
				__( 'Medium confidence (%1$d%%)', 'flux-importer' ),
				percent
			),
			className: 'bg-yellow-50 text-yellow-700',
		};
	}
	return {
		text: sprintf(
			/* translators: %1$d: percentage. */
			__( 'Low confidence (%1$d%%)', 'flux-importer' ),
			percent
		),
		className: 'bg-red-50 text-red-700',
	};
}

/**
 * What the last suggestion said about itself, shown under the rules it filled.
 *
 * @param {Object} props        Props.
 * @param {Object} props.result The suggest-mappings response, or null.
 */
export function SuggestionSummary( { result } ) {
	if ( ! result ) {
		return null;
	}
	const chip = chipFor( Number( result.confidence ) || 0 );
	const dropped = Array.isArray( result.dropped ) ? result.dropped.length : 0;
	return (
		<div className="mt-3 rounded border border-gray-200 bg-gray-50 p-3 text-sm">
			<span
				className={ `rounded px-2 py-0.5 font-medium ${ chip.className }` }
			>
				{ chip.text }
			</span>
			{ result.reasoning && (
				<p className="mt-2 text-gray-700">{ result.reasoning }</p>
			) }
			{ dropped > 0 && (
				<p className="mt-2 text-gray-600">
					{ sprintf(
						/* translators: %d: number of suggestions the server did not apply. */
						_n(
							'%d suggestion was not applied.',
							'%d suggestions were not applied.',
							dropped,
							'flux-importer'
						),
						dropped
					) }
				</p>
			) }
		</div>
	);
}
