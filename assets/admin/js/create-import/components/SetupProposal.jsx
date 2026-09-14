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

function labelFor( slug, rows ) {
	const match = Array.isArray( rows )
		? rows.find( ( row ) => row.slug === slug )
		: null;
	return match?.label || slug;
}

function destinationLabel( result, postTypes, taxonomies ) {
	if ( result.entity_type === 'post' ) {
		if ( ! result.post_type ) {
			return __( 'Post', 'flux-importer' );
		}
		return sprintf(
			/* translators: %s: post type label. */
			__( 'Post → %s', 'flux-importer' ),
			labelFor( result.post_type, postTypes )
		);
	}
	if ( result.entity_type === 'term' ) {
		if ( ! result.taxonomy ) {
			return __( 'Term', 'flux-importer' );
		}
		return sprintf(
			/* translators: %s: taxonomy label. */
			__( 'Term → %s', 'flux-importer' ),
			labelFor( result.taxonomy, taxonomies )
		);
	}
	return __( 'User', 'flux-importer' );
}

/**
 * A card summarizing what "Detect setup" found, so the user can accept or discard it.
 *
 * @param {Object}   props             Props.
 * @param {Object}   props.result      The detect-setup response, or null.
 * @param {string}   props.currentPath The record path already set on the source.
 * @param {Object[]} props.postTypes   Row list of `{ slug, label, hierarchical }` post types.
 * @param {Object[]} props.taxonomies  Row list of `{ slug, label, hierarchical, post_types }` taxonomies.
 * @param {Function} props.onApply     Invoked when the user accepts the proposal.
 * @param {Function} props.onDismiss   Invoked when the user discards the proposal.
 */
export function SetupProposal( {
	result,
	currentPath,
	postTypes,
	taxonomies,
	onApply,
	onDismiss,
} ) {
	if ( ! result ) {
		return null;
	}

	const uniqueFields = Array.isArray( result.unique_fields )
		? result.unique_fields
		: [];
	const dropped = Array.isArray( result.dropped ) ? result.dropped.length : 0;
	// An empty record_path never gets a row: it means the model left it
	// unanswered (kept at the top level), not that it proposes clearing
	// whatever path is already configured.
	const recordPathChanged =
		Boolean( result.record_path ) &&
		result.record_path !== ( currentPath || '' );
	const chip = chipFor( Number( result.confidence ) || 0 );

	return (
		<div className="mt-3 rounded border border-gray-200 bg-gray-50 p-3 text-sm">
			<p className="font-medium text-gray-900">
				{ destinationLabel( result, postTypes, taxonomies ) }
			</p>
			{ uniqueFields.length > 0 && (
				<div className="mt-2">
					<p className="text-xs font-medium text-gray-700">
						{ _n(
							'Unique field:',
							'Unique fields:',
							uniqueFields.length,
							'flux-importer'
						) }
					</p>
					<ul className="mt-1 list-disc pl-5 text-gray-700">
						{ uniqueFields.map( ( field ) => (
							<li key={ field }>{ field }</li>
						) ) }
					</ul>
				</div>
			) }
			{ recordPathChanged && (
				<p className="mt-2 text-gray-700">
					{ sprintf(
						/* translators: %s: record path detected in the source. */
						__( 'Record path: %s', 'flux-importer' ),
						result.record_path
					) }
				</p>
			) }
			<span
				className={ `mt-2 inline-block rounded px-2 py-0.5 font-medium ${ chip.className }` }
			>
				{ chip.text }
			</span>
			{ result.reasoning && (
				<p className="mt-2 text-gray-700">{ result.reasoning }</p>
			) }
			{ dropped > 0 && (
				<p className="mt-2 text-gray-600">
					{ sprintf(
						/* translators: %d: number of proposed fields the server refused. */
						_n(
							'%d proposed detail was not applied.',
							'%d proposed details were not applied.',
							dropped,
							'flux-importer'
						),
						dropped
					) }
				</p>
			) }
			<div className="mt-3 flex items-center gap-3">
				<button
					type="button"
					onClick={ onApply }
					className="rounded bg-blue-600 px-4 py-2 text-sm text-white"
				>
					{ __( 'Apply', 'flux-importer' ) }
				</button>
				<button
					type="button"
					onClick={ onDismiss }
					className="rounded border border-gray-300 px-4 py-2 text-sm"
				>
					{ __( 'Dismiss', 'flux-importer' ) }
				</button>
			</div>
		</div>
	);
}
