import { Button } from '@wordpress/components';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { BookmarkIcon } from '../../ui/icons.jsx';
import { EmptyState } from '../../ui/states.jsx';
import { WIZARD_URL } from '../links.js';
import { TabContent, TabSummary } from '../TabContent.jsx';

/**
 * The Templates tab (Templates.dc.html). Until slice 5 lands its table, it shows its state
 * and the summary line.
 *
 * @param {Object} props
 * @param {Object} props.list The templates, from `useList`.
 * @return {JSX.Element} The tab.
 */
export function TemplatesTab( { list } ) {
	const n = list.total;
	return (
		<TabContent
			list={ list }
			loadingLabel={ __( 'Loading templates', 'flux-importer' ) }
			failedTitle={ __(
				'Templates could not be loaded.',
				'flux-importer'
			) }
			empty={
				<EmptyState
					icon={ <BookmarkIcon /> }
					title={ __( 'No templates yet', 'flux-importer' ) }
					text={ __(
						'Save one from the wizard: Options, Save as template.',
						'flux-importer'
					) }
				>
					{ WIZARD_URL ? (
						<Button variant="secondary" href={ WIZARD_URL }>
							{ __( 'Open the wizard', 'flux-importer' ) }
						</Button>
					) : null }
				</EmptyState>
			}
			summary={
				<TabSummary
					lead={ sprintf(
						/* translators: %s: a number of templates. */
						_n( '%s template', '%s templates', n, 'flux-importer' ),
						formatNumber( n )
					) }
					rest={ [
						__(
							'saved mappings you can reuse or share',
							'flux-importer'
						),
					] }
				/>
			}
		/>
	);
}
