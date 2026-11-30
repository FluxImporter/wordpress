import { listOrNone } from '../../api.js';

/**
 * The Templates tab's list: `GET flux-importer/v1/templates`, EmDash's `templates/list`.
 * Slice 1 (Task 4) adds the route; slice 5 (Task 8) fills this module in.
 *
 * @return {Promise<Object[]>} The saved templates.
 */
export const listTemplates = () => listOrNone( 'templates' );
