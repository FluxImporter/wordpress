import { createContext, useContext } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

export const WizardContext = createContext( null );

/**
 * The wizard's state, its dispatch, the site's post types and taxonomies, and the current step's
 * heading (focused when the step changes).
 *
 * @return {Object} The context.
 */
export function useWizard() {
	return useContext( WizardContext );
}

/**
 * A step's name, in words.
 *
 * @param {string} step The step.
 * @return {string} Its name.
 */
export const stepLabel = ( step ) =>
	( {
		source: __( 'Source', 'flux-importer' ),
		map: __( 'Map', 'flux-importer' ),
		preview: __( 'Preview', 'flux-importer' ),
		run: __( 'Run', 'flux-importer' ),
	} )[ step ];
