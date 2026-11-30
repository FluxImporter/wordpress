import { listOrNone } from '../../api.js';

/**
 * The Jobs tab's list: `GET flux-importer/v1/jobs`, EmDash's `jobs/summaries` (real imports,
 * not dry runs). Slice 6 (Task 9) adds the route and fills this module in.
 *
 * @return {Promise<Object[]>} The jobs, each with at least `id` and `status`.
 */
export const listJobs = () => listOrNone( 'jobs' );
