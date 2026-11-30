import { listOrNone } from '../../api.js';

/**
 * The Sources tab's list: `GET flux-importer/v1/sources`, EmDash's `sources/list`.
 * Slice 3 (Task 6) adds the route and fills this module in.
 *
 * @return {Promise<Object[]>} The saved URL sources.
 */
export const listSources = () => listOrNone( 'sources' );
