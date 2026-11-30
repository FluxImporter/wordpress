import { listOrNone } from '../../api.js';

/**
 * The Schedules tab's list: `GET flux-importer/v1/schedules`, EmDash's `schedules/list`.
 * Slice 4 (Task 7) adds the route and fills this module in.
 *
 * @return {Promise<Object[]>} The schedules.
 */
export const listSchedules = () => listOrNone( 'schedules' );
