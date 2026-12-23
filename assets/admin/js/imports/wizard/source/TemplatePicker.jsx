import { Button, SelectControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	applyPreset,
	getTemplate,
	listPresets,
	listTemplates,
} from '../api.js';
import { useWizard } from '../context.js';
import { failure, presetFailure, Problem } from './tabs.jsx';

/**
 * The kind the presets are listed for: a saved source's own, `upload` for an upload, and null
 * until there is data.
 *
 * @param {?Object} source The wizard's source.
 * @return {?string} The kind.
 */
const presetSourceKind = ( source ) =>
	null === source ? null : source.sourceKind ?? source.kind;

/**
 * Start from a preset · optional (design appendix §2.5): the presets an add-on offers, under the
 * saved templates, and only when it offers some; once the data is chosen, only those offered for
 * its source's kind. Using one, once the data is chosen, asks
 * `presets/apply` which of its variants the data matches; that variant's `source` block becomes how
 * the data is read, and Map loads the preset's mapping for the post type. The add-on's refusal
 * (its own check, a feed of another shape) is shown here and changes nothing.
 *
 * @return {?JSX.Element} The group, or nothing without presets.
 */
function PresetPicker() {
	const { state, dispatch } = useWizard();
	const [ list, setList ] = useState( null );
	const [ chosen, setChosen ] = useState( '' );
	const [ busy, setBusy ] = useState( false );
	const [ problem, setProblem ] = useState( null );
	const live = useRef( true );

	const sourceKind = presetSourceKind( state.source );

	useEffect( () => {
		live.current = true;
		return () => {
			live.current = false;
		};
	}, [] );

	useEffect( () => {
		// An answer for a kind the admin has since left is dropped.
		let current = true;
		setProblem( null );
		listPresets( sourceKind )
			.then( ( l ) => current && setList( l ) )
			.catch( ( e ) => current && setProblem( failure( e ) ) );
		return () => {
			current = false;
		};
	}, [ sourceKind ] );

	if ( ( null === list || 0 === list.length ) && null === problem ) {
		return null;
	}
	const hasData = null !== state.source;
	const use = async () => {
		setProblem( null );
		setBusy( true );
		try {
			const found = await applyPreset( {
				preset: chosen,
				source: state.source,
			} );
			if ( live.current ) {
				dispatch( {
					type: 'presetChosen',
					preset: found.preset,
					variant: found.variant,
					sourceBlock: found.source,
				} );
			}
		} catch ( e ) {
			if ( live.current ) {
				setProblem( presetFailure( e ) );
			}
		} finally {
			if ( live.current ) {
				setBusy( false );
			}
		}
	};
	// A choice the data's kind doesn't offer shows as none.
	const selected = ( list ?? [] ).find( ( p ) => p.id === chosen );

	return (
		<fieldset className="flux-wizard-template">
			<legend>
				<h3 className="flux-wizard-section">
					{ __( 'Start from a preset', 'flux-importer' ) }{ ' ' }
					<span className="description">
						{ __( '· optional', 'flux-importer' ) }
					</span>
				</h3>
			</legend>
			{ ( list ?? [] ).length > 0 ? (
				<div className="flux-wizard-template__row">
					<SelectControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						label={ __( 'Preset', 'flux-importer' ) }
						value={ selected?.id ?? '' }
						help={ selected?.description }
						options={ [
							{
								value: '',
								label: __( 'Choose a preset', 'flux-importer' ),
							},
							...list.map( ( p ) => ( {
								value: p.id,
								label: p.label,
							} ) ),
						] }
						onChange={ setChosen }
					/>
					<Button
						variant="secondary"
						isBusy={ busy }
						disabled={ busy || ! selected || ! hasData }
						aria-describedby={
							hasData ? undefined : 'flux-wizard-preset-help'
						}
						onClick={ use }
					>
						{ __( 'Use preset', 'flux-importer' ) }
					</Button>
				</div>
			) : null }
			{ ! hasData ? (
				<p id="flux-wizard-preset-help" className="description">
					{ __(
						'Choose the data, then use the preset.',
						'flux-importer'
					) }
				</p>
			) : null }
			{ state.preset ? (
				<p className="description" role="status">
					{ sprintf(
						/* translators: 1: a preset's name, such as RSS or Atom feed, 2: the feed format it matched, such as RSS 2.0. */
						__( 'Using %1$s, read as %2$s.', 'flux-importer' ),
						state.preset.label,
						state.preset.variant.label
					) }
				</p>
			) : null }
			{ problem ? <Problem text={ problem } /> : null }
		</fieldset>
	);
}

/**
 * Start from a template · optional (spec §3): a saved template, loaded once the data is chosen.
 * Loading fills Map from it and reads the data with its settings; a template that needs re-mapping
 * opens Map, any other goes on to Preview. `?template=` preselects one. The presets an add-on
 * offers follow it.
 *
 * @param {Object}   props
 * @param {Function} props.onLoaded Called once a template that needs no re-mapping is loaded.
 * @return {JSX.Element} The picker.
 */
export function TemplatePicker( { onLoaded } ) {
	const { state, dispatch, template: asked } = useWizard();
	const [ list, setList ] = useState( null );
	const [ chosen, setChosen ] = useState( asked ?? '' );
	const [ busy, setBusy ] = useState( false );
	const [ problem, setProblem ] = useState( null );
	const live = useRef( true );

	useEffect( () => {
		live.current = true;
		listTemplates()
			.then( ( l ) => live.current && setList( l.items ) )
			.catch( ( e ) => live.current && setProblem( failure( e ) ) );
		return () => {
			live.current = false;
		};
	}, [] );

	const hasData = null !== state.source;
	const load = async () => {
		setProblem( null );
		setBusy( true );
		try {
			const row = await getTemplate( chosen );
			if ( ! live.current ) {
				return;
			}
			dispatch( {
				type: 'templateLoaded',
				base: {
					id: row.id,
					name: row.name,
					revision: row.revision,
					template: row.template,
					needsRemap: true === row.needsRemap,
					remap: row.remap ?? null,
				},
			} );
			if ( true !== row.needsRemap ) {
				onLoaded();
			}
		} catch ( e ) {
			if ( live.current ) {
				setProblem( failure( e ) );
			}
		} finally {
			if ( live.current ) {
				setBusy( false );
			}
		}
	};

	const options = ( list ?? [] ).map( ( t ) => ( {
		value: t.id,
		label: t.needsRemap
			? sprintf(
					/* translators: %s: a template's name. */
					__( '%s (needs re-mapping)', 'flux-importer' ),
					t.name
			  )
			: t.name,
	} ) );

	return (
		<>
			<fieldset className="flux-wizard-template">
				<legend>
					<h3 className="flux-wizard-section">
						{ __( 'Start from a template', 'flux-importer' ) }{ ' ' }
						<span className="description">
							{ __( '· optional', 'flux-importer' ) }
						</span>
					</h3>
				</legend>
				{ null !== list && 0 === list.length ? (
					<p className="description">
						{ __(
							'No saved templates. Tick Save as template under Options in Map to save one.',
							'flux-importer'
						) }
					</p>
				) : (
					<div className="flux-wizard-template__row">
						<SelectControl
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							label={ __( 'Saved template', 'flux-importer' ) }
							value={ chosen }
							options={ [
								{
									value: '',
									label: __(
										'Choose a template',
										'flux-importer'
									),
								},
								...options,
							] }
							onChange={ setChosen }
						/>
						<Button
							variant="secondary"
							isBusy={ busy }
							disabled={ busy || '' === chosen || ! hasData }
							aria-describedby={
								hasData
									? undefined
									: 'flux-wizard-template-help'
							}
							onClick={ load }
						>
							{ __( 'Load template', 'flux-importer' ) }
						</Button>
					</div>
				) }
				{ ! hasData ? (
					<p id="flux-wizard-template-help" className="description">
						{ __(
							'Choose the data, then use the template.',
							'flux-importer'
						) }
					</p>
				) : null }
				{ problem ? <Problem text={ problem } /> : null }
			</fieldset>
			<PresetPicker />
		</>
	);
}
