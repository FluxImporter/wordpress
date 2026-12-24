import { __ } from '@wordpress/i18n';
import { createTemplate, updateTemplate } from '../api.js';
import { draftOf, publishWarningOf } from '../state.js';
import { failure } from '../source/tabs.jsx';

/**
 * Saving the template before the dry run (spec §6): the real run is the dry run's job started, so
 * the template it runs is saved first. A template waiting for re-mapping is saved whatever the save
 * choice says (Ruling 23): that save is what clears `needs_remap`.
 */

/**
 * A saved template's row as the wizard keeps it in `base`.
 *
 * @param {Object} row The route's `template`.
 * @return {Object} The base.
 */
export const baseOf = ( row ) => ( {
	id: row.id,
	name: row.name,
	revision: row.revision,
	template: row.template,
	needsRemap: true === row.needsRemap,
	remap: row.remap ?? null,
	publishWarning: row.publishWarning ?? null,
} );

/**
 * Saves the draft when the wizard's state says to.
 *
 * @param {Object} state The wizard's state.
 * @return {Promise<?Object>} The saved template's base, or null when nothing was saved.
 */
export async function saveChoice( state ) {
	const { base, save, remap } = state;
	if ( base && ( remap || 'update' === save.kind ) ) {
		const answer = await updateTemplate(
			base.id,
			base.revision,
			draftOf( state ),
			publishWarningOf( state )
		);
		return baseOf( answer.template );
	}
	if ( 'new' === save.kind ) {
		const answer = await createTemplate(
			save.name.trim(),
			draftOf( state ),
			publishWarningOf( state )
		);
		return baseOf( answer.template );
	}
	return null;
}

/**
 * Why saving failed, in words.
 *
 * @param {Object} e apiFetch's error.
 * @return {string} The sentence.
 */
export function saveRefusal( e ) {
	switch ( e?.code ) {
		case 'name_taken':
			return __(
				'A template with this name exists. Choose another name.',
				'flux-importer'
			);
		case 'template_changed':
			return __(
				'The template changed elsewhere since it was loaded. Save as a new template, or run without saving.',
				'flux-importer'
			);
		case 'invalid_template': {
			const problems = e?.data?.problems ?? [];
			if ( problems.length > 0 ) {
				// The routes give each problem as one sentence ("fields.x: …").
				return problems
					.map( ( p ) =>
						'string' === typeof p
							? p
							: `${ p.path }: ${ p.message }`
					)
					.join( ' ' );
			}
			return failure( e );
		}
		default:
			return failure( e );
	}
}
