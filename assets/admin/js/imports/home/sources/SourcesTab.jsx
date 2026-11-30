import { createInterpolateElement } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { LinkIcon } from '../../ui/icons.jsx';
import { EmptyState } from '../../ui/states.jsx';
import { PRICING_URL } from '../links.js';
import { TabContent, TabSummary } from '../TabContent.jsx';

function PricingLink( { children } ) {
	return (
		<a href={ PRICING_URL } target="_blank" rel="noopener noreferrer">
			{ children }
			<span className="screen-reader-text">
				{ ' ' }
				{ __( '(opens in a new tab)', 'flux-importer' ) }
			</span>
		</a>
	);
}

/**
 * Plan P19: the free plugin's one Pro mention. It lives here, in the Sources empty state,
 * and nowhere else (wordpress.org guideline 11). A link, not a request.
 *
 * @return {JSX.Element} The line.
 */
function ProLine() {
	return (
		<p className="flux-imports-empty__text flux-imports-pro">
			{ createInterpolateElement(
				__(
					'FTP, FTPS, SFTP and SQL Server sources come with <a>Flux Importer Pro</a>.',
					'flux-importer'
				),
				{ a: <PricingLink /> }
			) }
		</p>
	);
}

/**
 * The Sources tab (Sources.dc.html). Until slice 3 lands its table and credentials, it
 * shows its state and the summary line.
 *
 * @param {Object} props
 * @param {Object} props.list The URL sources, from `useList`.
 * @return {JSX.Element} The tab.
 */
export function SourcesTab( { list } ) {
	const n = list.items.length;
	return (
		<TabContent
			list={ list }
			loadingLabel={ __( 'Loading sources', 'flux-importer' ) }
			failedTitle={ __(
				'Sources could not be loaded.',
				'flux-importer'
			) }
			empty={
				<EmptyState
					icon={ <LinkIcon /> }
					title={ __( 'No URL sources yet', 'flux-importer' ) }
					text={ __(
						'Feeds that imports and schedules fetch.',
						'flux-importer'
					) }
				>
					<ProLine />
				</EmptyState>
			}
			summary={
				<TabSummary
					lead={ sprintf(
						/* translators: %s: a number of URL sources. */
						_n(
							'%s URL source',
							'%s URL sources',
							n,
							'flux-importer'
						),
						formatNumber( n )
					) }
				/>
			}
		/>
	);
}
