import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { ListIcon } from '../../ui/icons.jsx';
import { EmptyState } from '../../ui/states.jsx';
import { TabContent, TabSummary } from '../TabContent.jsx';

const count = ( items, status ) =>
	items.filter( ( job ) => status === job.status ).length;

/**
 * The Jobs tab (Jobs.dc.html). Until slice 6 lands its table, it shows its state and the
 * summary line.
 *
 * @param {Object} props
 * @param {Object} props.list The jobs, from `useList`.
 * @return {JSX.Element} The tab.
 */
export function JobsTab( { list } ) {
	const running = count( list.items, 'running' );
	const failed = count( list.items, 'failed' );
	return (
		<TabContent
			list={ list }
			loadingLabel={ __( 'Loading the imports', 'flux-importer' ) }
			failedTitle={ __(
				'Imports could not be loaded.',
				'flux-importer'
			) }
			empty={
				<EmptyState
					icon={ <ListIcon /> }
					title={ __( 'No imports yet', 'flux-importer' ) }
					text={ __(
						'Bring in a CSV, JSON, XML or Excel file, or a URL feed. Every run shows up here.',
						'flux-importer'
					) }
				/>
			}
			summary={
				<TabSummary
					lead={ sprintf(
						/* translators: %s: a number of imports. */
						_n(
							'%s import',
							'%s imports',
							list.items.length,
							'flux-importer'
						),
						formatNumber( list.items.length )
					) }
					rest={ [
						running > 0
							? sprintf(
									/* translators: %s: a number of imports. */
									_n(
										'%s running',
										'%s running',
										running,
										'flux-importer'
									),
									formatNumber( running )
							  )
							: '',
						failed > 0
							? sprintf(
									/* translators: %s: a number of imports. */
									_n(
										'%s failed',
										'%s failed',
										failed,
										'flux-importer'
									),
									formatNumber( failed )
							  )
							: '',
					] }
				/>
			}
		/>
	);
}
