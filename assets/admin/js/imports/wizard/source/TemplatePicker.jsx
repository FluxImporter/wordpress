import { Button, SelectControl } from '@wordpress/components';
import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { getTemplate, listTemplates } from '../api.js';
import { useWizard } from '../context.js';
import { failure, Problem } from './tabs.jsx';

/**
 * Start from a template · optional (spec §3): a saved template, loaded once the data is chosen.
 * Loading fills Map from it and reads the data with its settings; a template that needs re-mapping
 * opens Map, any other goes on to Preview. `?template=` preselects one.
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
							hasData ? undefined : 'flux-wizard-template-help'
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
	);
}
