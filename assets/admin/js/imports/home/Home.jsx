import { TabPanel } from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import { formatNumber } from '../ui/format.js';
import { MarkIcon } from '../ui/icons.jsx';
import { Forbidden } from '../ui/states.jsx';
import { listJobs } from './jobs/api.js';
import { JobsTab } from './jobs/JobsTab.jsx';
import { WIZARD_URL } from './links.js';
import { listSchedules } from './schedules/api.js';
import { SchedulesTab } from './schedules/SchedulesTab.jsx';
import { listSources } from './sources/api.js';
import { SourcesTab } from './sources/SourcesTab.jsx';
import { listTemplates } from './templates/api.js';
import { TemplatesTab } from './templates/TemplatesTab.jsx';
import { useList } from './useList.js';
import { TABS, useTab } from './useTab.js';

const labels = () => ( {
	jobs: __( 'Jobs', 'flux-importer' ),
	templates: __( 'Templates', 'flux-importer' ),
	sources: __( 'Sources', 'flux-importer' ),
	schedules: __( 'Schedules', 'flux-importer' ),
} );

/**
 * A tab's label with its count, once the list is read. The count is seen, not read: the
 * tab's summary line says it in words.
 *
 * @param {Object} props
 * @param {string} props.label The tab's name.
 * @param {Object} props.list  The tab's list, from `useList`.
 * @return {JSX.Element} The label.
 */
function TabLabel( { label, list } ) {
	return (
		<>
			{ label }
			{ 'ready' === list.status ? (
				<span className="flux-imports-tabs__count" aria-hidden="true">
					{ formatNumber( list.total ) }
				</span>
			) : null }
		</>
	);
}

function Title() {
	return (
		<h1 className="wp-heading-inline flux-imports-title">
			<MarkIcon />
			{ __( 'Imports', 'flux-importer' ) }
		</h1>
	);
}

/**
 * The Imports home (Home.dc.html): the title, New import (once there is a wizard), and the Jobs, Templates, Sources
 * and Schedules tabs with their counts. The open tab lives in `?tab=`. A 403 from any list
 * replaces New import and the tabs.
 *
 * @return {JSX.Element} The page.
 */
export function Home() {
	const [ tab, goTo ] = useTab();
	const lists = {
		jobs: useList( listJobs ),
		templates: useList( listTemplates ),
		sources: useList( listSources ),
		schedules: useList( listSchedules ),
	};

	if ( Object.values( lists ).some( ( l ) => 'forbidden' === l.status ) ) {
		return (
			<div className="flux-imports">
				<Title />
				<hr className="wp-header-end" />
				<Forbidden />
			</div>
		);
	}

	const label = labels();
	const panels = {
		jobs: () => <JobsTab list={ lists.jobs } />,
		templates: () => (
			<TemplatesTab
				list={ lists.templates }
				schedules={ lists.schedules }
			/>
		),
		sources: () => (
			<SourcesTab list={ lists.sources } schedules={ lists.schedules } />
		),
		schedules: () => (
			<SchedulesTab
				list={ lists.schedules }
				templates={ lists.templates }
				sources={ lists.sources }
				goTo={ goTo }
			/>
		),
	};

	return (
		<div className="flux-imports">
			<Title />
			{ WIZARD_URL ? (
				<a href={ WIZARD_URL } className="page-title-action">
					{ __( 'New import', 'flux-importer' ) }
				</a>
			) : null }
			<hr className="wp-header-end" />
			<TabPanel
				className="flux-imports-tabs"
				tabs={ TABS.map( ( id ) => ( {
					name: id,
					title: (
						<TabLabel label={ label[ id ] } list={ lists[ id ] } />
					),
				} ) ) }
				initialTabName={ tab }
				onSelect={ goTo }
			>
				{ ( selected ) => (
					<div className="flux-imports-panel">
						{ panels[ selected.name ]() }
					</div>
				) }
			</TabPanel>
		</div>
	);
}
