import apiFetch from '@wordpress/api-fetch';
import { listOrNone, NAMESPACE } from '../../api.js';

/**
 * The Templates tab's list: `GET flux-importer/v1/templates`, EmDash's `templates/list`.
 *
 * @return {Promise<{items: Object[], total: number}>} The saved templates.
 */
export const listTemplates = () => listOrNone( 'templates' );

/**
 * A template as a file: `GET flux-importer/v1/templates/{id}/export`, EmDash's `templates/export`.
 *
 * @param {string} id The template.
 * @return {Promise<{filename: string, file: Object}>} The file and its name.
 */
export const exportTemplate = ( id ) =>
	apiFetch( {
		path: `${ NAMESPACE }/templates/${ encodeURIComponent( id ) }/export`,
	} );

/**
 * Saves a template from a file: `POST flux-importer/v1/templates/import`, EmDash's
 * `templates/import`. A template made on another platform is saved waiting to be re-mapped.
 *
 * @param {{file: Object, name?: string}} input The file, and a new name.
 * @return {Promise<{template: Object, check: Object}>} The saved template and its check.
 */
export const importTemplate = ( input ) =>
	apiFetch( {
		path: `${ NAMESPACE }/templates/import`,
		method: 'POST',
		data: input,
	} );

/**
 * Deletes a template at `revision`: `DELETE flux-importer/v1/templates/{id}`.
 *
 * @param {string} id       The template.
 * @param {number} revision The revision read.
 * @return {Promise<{deleted: boolean}>} The answer.
 */
export const deleteTemplate = ( id, revision ) =>
	apiFetch( {
		path: `${ NAMESPACE }/templates/${ encodeURIComponent(
			id
		) }?revision=${ revision }`,
		method: 'DELETE',
	} );

/**
 * Hands the browser a JSON file to save, pretty-printed as EmDash's `saveJson` writes it.
 *
 * @param {Object} value    The file's content.
 * @param {string} filename Its name.
 */
export function saveJson( value, filename ) {
	const blob = new Blob( [ JSON.stringify( value, null, 2 ) ], {
		type: 'application/json',
	} );
	const url = URL.createObjectURL( blob );
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = filename;
	document.body.appendChild( link );
	link.click();
	link.remove();
	// Later, as EmDash's `saveJson`: some browsers lose a download revoked at once.
	setTimeout( () => URL.revokeObjectURL( url ), 0 );
}
