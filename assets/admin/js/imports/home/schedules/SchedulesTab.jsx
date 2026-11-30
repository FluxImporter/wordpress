import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { CheckIcon, CircleIcon, ClockIcon } from '../../ui/icons.jsx';
import { EmptyState } from '../../ui/states.jsx';
import { TabContent, TabSummary } from '../TabContent.jsx';

function Check( { done, children } ) {
	return (
		<li className={ done ? 'is-done' : undefined }>
			{ done ? <CheckIcon /> : <CircleIcon /> }
			{ children }
		</li>
	);
}

/**
 * What a schedule still needs: a saved template and a saved URL source. Each line shows
 * once its list is read.
 *
 * @param {Object} props
 * @param {Object} props.templates The templates, from `useList`.
 * @param {Object} props.sources   The URL sources, from `useList`.
 * @return {JSX.Element} The checklist.
 */
function Missing( { templates, sources } ) {
	const t = templates.items.length;
	const s = sources.items.length;
	return (
		<ul className="flux-imports-checklist">
			{ 'ready' === templates.status ? (
				<Check done={ t > 0 }>
					{ t > 0
						? sprintf(
								/* translators: %s: a number of templates. */
								_n(
									'%s template saved',
									'%s templates saved',
									t,
									'flux-importer'
								),
								formatNumber( t )
						  )
						: __( 'No template saved yet', 'flux-importer' ) }
				</Check>
			) : null }
			{ 'ready' === sources.status ? (
				<Check done={ s > 0 }>
					{ s > 0
						? sprintf(
								/* translators: %s: a number of URL sources. */
								_n(
									'%s URL source saved',
									'%s URL sources saved',
									s,
									'flux-importer'
								),
								formatNumber( s )
						  )
						: __( 'No URL source yet', 'flux-importer' ) }
				</Check>
			) : null }
		</ul>
	);
}

/**
 * The Schedules tab (Schedules.dc.html). Until slice 4 lands its table, it shows its state,
 * what a schedule still needs, and the summary line.
 *
 * @param {Object} props
 * @param {Object} props.list      The schedules, from `useList`.
 * @param {Object} props.templates The templates, from `useList`.
 * @param {Object} props.sources   The URL sources, from `useList`.
 * @return {JSX.Element} The tab.
 */
export function SchedulesTab( { list, templates, sources } ) {
	const n = list.items.length;
	return (
		<TabContent
			list={ list }
			loadingLabel={ __( 'Loading schedules', 'flux-importer' ) }
			failedTitle={ __(
				'Schedules could not be loaded.',
				'flux-importer'
			) }
			empty={
				<EmptyState
					icon={ <ClockIcon /> }
					title={ __( 'No schedules yet', 'flux-importer' ) }
					text={ __(
						'A schedule runs a saved template on a saved URL source, on a timer.',
						'flux-importer'
					) }
				>
					<Missing templates={ templates } sources={ sources } />
				</EmptyState>
			}
			summary={
				<TabSummary
					lead={ sprintf(
						/* translators: %s: a number of schedules. */
						_n( '%s schedule', '%s schedules', n, 'flux-importer' ),
						formatNumber( n )
					) }
				/>
			}
		/>
	);
}
