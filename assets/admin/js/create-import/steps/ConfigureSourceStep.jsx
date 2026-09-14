import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { ApiSourceConfig } from '../components/ApiSourceConfig.jsx';
import {
	FileSourceConfig,
	pathKeyFor,
} from '../components/FileSourceConfig.jsx';
import { DetectSetupButton } from '../components/DetectSetupButton.jsx';
import { SetupProposal } from '../components/SetupProposal.jsx';
import { ConfirmDialog } from '../../shared/ConfirmDialog.jsx';
import { useDetectSetup } from '../../shared/useDetectSetup.js';
import { usePostTypes } from '../../shared/usePostTypes.js';
import { useTaxonomies } from '../../shared/useTaxonomies.js';
import { readAiConfigured } from '../../shared/readAiConfigured.js';
import { isRunnableSource } from '../../shared/isRunnableSource.js';

/**
 * Joins the overwrite terms into one phrase, e.g. "the destination and the unique fields".
 *
 * Assembled with sprintf rather than Array.join so a locale supplies its own
 * conjunction and can reorder the parts. Only three terms exist, so the cases below
 * are exhaustive.
 *
 * @param {string[]} terms Up to three already-translated noun phrases.
 * @return {string} The joined phrase.
 */
function joinTerms( terms ) {
	// The dialog only opens with at least one term, but an empty list degrades to an
	// empty phrase rather than to "undefined" in front of the user.
	if ( 2 > terms.length ) {
		return terms[ 0 ] ?? '';
	}
	if ( 2 === terms.length ) {
		return sprintf(
			/* translators: 1: first thing that will be overwritten, 2: second thing. */
			__( '%1$s and %2$s', 'flux-importer' ),
			terms[ 0 ],
			terms[ 1 ]
		);
	}
	return sprintf(
		/* translators: 1: first thing that will be overwritten, 2: second thing, 3: third thing. */
		__( '%1$s, %2$s and %3$s', 'flux-importer' ),
		terms[ 0 ],
		terms[ 1 ],
		terms[ 2 ]
	);
}

export function ConfigureSourceStep( {
	sourceConfig,
	updateSourceConfig,
	destinationType,
	postType,
	taxonomy,
	mapping,
	setDestinationType,
	setPostType,
	setTaxonomy,
	updateMapping,
} ) {
	const type = sourceConfig?.type ?? '';
	const detect = useDetectSetup();
	const { postTypes } = usePostTypes();
	const { taxonomies } = useTaxonomies();
	const [ confirming, setConfirming ] = useState( false );
	const [ applied, setApplied ] = useState( false );
	const aiConfigured = readAiConfigured();
	// Once applied, the proposal is force-hidden even if the hook's own state
	// hasn't re-rendered yet — the card carries a live Apply that would re-arm
	// the confirm dialog on a second click, so it must not linger.
	const proposal = applied ? null : detect.result;
	const existingPath =
		sourceConfig[ pathKeyFor( sourceConfig.file_type ) ] ?? '';

	// The same reset Step 5 does on a hand edit: a standing proposal describes
	// the source as it was when detected, so any edit makes it stale.
	//
	// The acknowledgement is treated differently from the proposal. A file source
	// detects its own record path moments after upload and that write lands here
	// too; clearing the status line for it would erase the only sign that Apply
	// wrote to steps the user cannot see, for a change the user never made. The
	// proposal is still reset either way, because the sample really did change.
	const handleSourceConfigChange = ( partial, meta ) => {
		detect.reset();
		setConfirming( false );
		if ( ! meta?.autoDetected ) {
			setApplied( false );
		}
		updateSourceConfig( partial );
	};

	const handleDetectClick = () => {
		setApplied( false );
		detect.detect( { type, config: sourceConfig } );
	};

	// What this click would actually overwrite. Each term is both the reason the
	// dialog opens and a phrase in its body, so the warning cannot name something
	// Apply leaves alone — or stay silent about something it replaces.
	const proposedUnique = Array.isArray( proposal?.unique_fields )
		? proposal.unique_fields
		: [];
	const currentUnique = Array.isArray( mapping?.unique_fields )
		? mapping.unique_fields
		: [];
	const proposedPath = proposal?.record_path ?? '';
	// Fires only on a genuine change, not merely because a path already exists — a
	// file source gets one automatically on upload, and nagging on almost every
	// file import would just teach the user to click through.
	const pathWouldChange =
		'' !== proposedPath &&
		'' !== existingPath &&
		proposedPath !== existingPath;
	const overwriteTerms = [];
	if ( destinationType || postType || taxonomy ) {
		overwriteTerms.push( __( 'the destination', 'flux-importer' ) );
	}
	if ( pathWouldChange ) {
		overwriteTerms.push( __( 'the record path', 'flux-importer' ) );
	}
	if ( proposedUnique.length > 0 && currentUnique.length > 0 ) {
		overwriteTerms.push( __( 'the unique fields', 'flux-importer' ) );
	}

	const applyProposal = () => {
		if ( ! proposal ) {
			return;
		}
		setDestinationType( proposal.entity_type );
		// Written only when the proposal actually carries one. An answer of
		// entity_type "post" with an empty post_type — which happens whenever the
		// model omits it or the post-filter drops it as unknown_post_type — must not
		// wipe a post type the user chose, least of all silently: the card shows
		// only "Post" and never names what would be cleared.
		if ( 'post' === proposal.entity_type && proposal.post_type ) {
			setPostType( proposal.post_type );
		}
		if ( 'term' === proposal.entity_type && proposal.taxonomy ) {
			setTaxonomy( proposal.taxonomy );
		}
		if ( proposal.record_path ) {
			updateSourceConfig( {
				[ pathKeyFor( sourceConfig.file_type ) ]: proposal.record_path,
			} );
		}
		if (
			Array.isArray( proposal.unique_fields ) &&
			proposal.unique_fields.length > 0
		) {
			// updateMapping() replaces the whole object, so the current mapping
			// is spread first — losing this spread would destroy every existing
			// mapping rule.
			updateMapping( {
				...( mapping || {} ),
				unique_fields: proposal.unique_fields,
			} );
		}
		setConfirming( false );
		setApplied( true );
		detect.reset();
	};

	const handleApply = () => {
		if ( ! proposal ) {
			return;
		}
		if ( overwriteTerms.length > 0 ) {
			setConfirming( true );
			return;
		}
		applyProposal();
	};

	const handleDismiss = () => {
		detect.reset();
		setConfirming( false );
	};

	if ( ! type ) {
		return (
			<div>
				<h2 className="mb-2 text-lg font-semibold">
					{ __( 'Configure source', 'flux-importer' ) }
				</h2>
				<p className="text-gray-600">
					{ __(
						'Pick a source type in Step 1 first.',
						'flux-importer'
					) }
				</p>
			</div>
		);
	}

	if ( 'api' === type || 'file' === type ) {
		return (
			<div>
				<DetectSetupButton
					aiConfigured={ aiConfigured }
					isLoading={ detect.isLoading }
					isReady={ isRunnableSource( sourceConfig ) }
					onClick={ handleDetectClick }
				/>
				{ detect.error && (
					<div
						role="alert"
						className="mt-3 rounded border border-red-200 bg-red-50 p-3 text-sm text-red-700"
					>
						{ detect.error.message ||
							__( 'Could not detect a setup.', 'flux-importer' ) }
						{ 409 === detect.error.status && (
							<>
								{ ' ' }
								<a
									href="admin.php?page=flux-importer-settings"
									className="underline"
								>
									{ __( 'Open Settings', 'flux-importer' ) }
								</a>
							</>
						) }
					</div>
				) }
				<SetupProposal
					result={ proposal }
					currentPath={ existingPath }
					postTypes={ postTypes }
					taxonomies={ taxonomies }
					onApply={ handleApply }
					onDismiss={ handleDismiss }
				/>
				{ applied && (
					<p
						role="status"
						className="mt-3 rounded border border-green-200 bg-green-50 p-3 text-sm text-green-800"
					>
						{ __(
							'Setup applied. Check the destination on Step 4 and the unique fields on Step 5.',
							'flux-importer'
						) }
					</p>
				) }
				{ confirming && (
					<ConfirmDialog
						title={ __(
							'Apply the detected setup?',
							'flux-importer'
						) }
						body={ sprintf(
							/* translators: %s: what will be overwritten, e.g. "the destination and the unique fields". */
							__(
								'This overwrites %s already set on this importer.',
								'flux-importer'
							),
							joinTerms( overwriteTerms )
						) }
						confirmLabel={ __( 'Apply anyway', 'flux-importer' ) }
						onConfirm={ applyProposal }
						onCancel={ () => setConfirming( false ) }
					/>
				) }
				{ 'api' === type ? (
					<ApiSourceConfig
						sourceConfig={ sourceConfig }
						updateSourceConfig={ handleSourceConfigChange }
					/>
				) : (
					<FileSourceConfig
						sourceConfig={ sourceConfig }
						updateSourceConfig={ handleSourceConfigChange }
					/>
				) }
			</div>
		);
	}

	// Only reachable for a type added through the flux_importer_import_sources
	// filter, or stored on an importer created before that type was removed.
	return (
		<div>
			<h2 className="mb-2 text-lg font-semibold">
				{ __( 'Configure source', 'flux-importer' ) }
			</h2>
			<p className="text-gray-600">
				{ sprintf(
					// translators: %s: the stored source type, e.g. "database".
					__(
						'The "%s" source type has no configuration screen.',
						'flux-importer'
					),
					type
				) }
			</p>
			<p className="mt-2 text-gray-600">
				{ __(
					'Choose API or File in Step 1, or ask whoever registered this source type to supply its configuration component.',
					'flux-importer'
				) }
			</p>
		</div>
	);
}
