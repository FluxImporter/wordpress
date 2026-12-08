import { TabPanel } from '@wordpress/components';
import { useEffect, useRef } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { useWizard } from '../context.js';
import { StepHeader } from '../StepHeader.jsx';
import { HowToRead, Sample } from './HowToRead.jsx';
import { offersPaging, PagingSettings } from './PagingSettings.jsx';
import { SavedTab, UploadTab, UrlTab } from './tabs.jsx';
import { TemplatePicker } from './TemplatePicker.jsx';

/**
 * Why Next can't leave Source, or null.
 *
 * @param {Object} state    The wizard's state.
 * @param {Object} sampling The sample's status.
 * @return {?string} The reason.
 */
function blocker( state, sampling ) {
	if ( null === state.source ) {
		return __( 'Choose the data to import', 'flux-importer' );
	}
	if ( state.source.formatToConfirm ) {
		return __( 'Confirm the format', 'flux-importer' );
	}
	if ( sampling.waiting ) {
		return __( 'Enter the records path', 'flux-importer' );
	}
	if ( sampling.error ) {
		return __( 'Fix how the data is read', 'flux-importer' );
	}
	if ( null === state.sample ) {
		return __( 'Wait for the sample', 'flux-importer' );
	}
	if ( 0 === state.sample.records.length ) {
		return __( 'Choose data with at least one record', 'flux-importer' );
	}
	return null;
}

/**
 * Step 1, Source (StepSource.dc.html, spec §3): upload a file, fetch a URL, or use a saved source;
 * then how to read it, the sample, and a template to start from.
 *
 * @return {JSX.Element} The step.
 */
export function SourceStep() {
	const { state, dispatch, sampling } = useWizard();
	const loaded = useRef( false );

	// A template loaded on Source goes on to Preview once its data is read.
	useEffect( () => {
		if ( loaded.current && state.sample?.records?.length > 0 ) {
			loaded.current = false;
			dispatch( { type: 'advanced', step: 'preview' } );
		}
	}, [ state.sample, dispatch ] );

	const tabs = [
		{ name: 'upload', title: __( 'Upload a file', 'flux-importer' ) },
		{ name: 'url', title: __( 'From a URL', 'flux-importer' ) },
		{ name: 'saved', title: __( 'Saved source', 'flux-importer' ) },
	];
	const panels = {
		upload: () => <UploadTab />,
		url: () => <UrlTab />,
		saved: () => <SavedTab />,
	};

	return (
		<div className="flux-wizard-step">
			<StepHeader
				step="source"
				summary={ __(
					'Choose a file, a URL or a saved source.',
					'flux-importer'
				) }
				next={ __( 'Next: Map', 'flux-importer' ) }
				blocked={ blocker( state, sampling ) }
				onNext={ () => dispatch( { type: 'advanced', step: 'map' } ) }
			/>
			<TabPanel
				className="flux-wizard-source-tabs"
				tabs={ tabs }
				initialTabName={
					'saved' === state.source?.kind ? 'saved' : 'upload'
				}
			>
				{ ( tab ) => (
					<div className="flux-wizard-panel">
						{ panels[ tab.name ]() }
					</div>
				) }
			</TabPanel>
			{ null !== state.source ? (
				<>
					<HowToRead />
					{ offersPaging( state ) ? <PagingSettings /> : null }
					<Sample />
				</>
			) : null }
			<TemplatePicker
				onLoaded={ () => {
					loaded.current = true;
				} }
			/>
		</div>
	);
}
