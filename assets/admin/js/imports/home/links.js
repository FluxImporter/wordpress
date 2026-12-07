/** The Imports home. */
export const HOME_URL = 'admin.php?page=flux-importer';

/** The New import wizard (Task 15). */
export const WIZARD_URL = 'admin.php?page=flux-importer&view=new';

/**
 * The wizard opened on a saved template: Source preselects it, and a template that needs
 * re-mapping opens in Map once the data is chosen (Ruling 23).
 *
 * @param {string} id The template.
 * @return {string} The URL.
 */
export const wizardFor = ( id ) =>
	`${ WIZARD_URL }&template=${ encodeURIComponent( id ) }`;

/**
 * An import's row on the Jobs tab, as the run log and the run emails link it.
 *
 * @param {number} id The import (job).
 * @return {string} The URL.
 */
export const jobUrl = ( id ) =>
	`${ HOME_URL }&tab=jobs&job=${ encodeURIComponent( id ) }`;

/** Plan P19: the free plugin's one Pro mention links here, and only from the Sources tab. */
export const PRICING_URL = 'https://www.fluximporter.com/pricing/';
