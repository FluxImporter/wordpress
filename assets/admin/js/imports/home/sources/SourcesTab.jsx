import { Button } from '@wordpress/components';
import { createInterpolateElement, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { formatNumber } from '../../ui/format.js';
import { LinkIcon } from '../../ui/icons.jsx';
import { EmptyState } from '../../ui/states.jsx';
import { PRICING_URL } from '../links.js';
import { TabContent, TabSummary } from '../TabContent.jsx';
import { AddSourceDialog } from './AddSourceDialog.jsx';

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
 * Add a source, the dialog it opens, and the line that says what was saved. The line belongs
 * to the tab, so the list reading again after a save does not take it away.
 *
 * @param {Object}      props
 * @param {string|null} props.saved   The name last saved, if any.
 * @param {Function}    props.onSaved Called with the saved row.
 * @param {Function}    props.onOpen  Called when the dialog opens.
 * @return {JSX.Element} The toolbar.
 */
function AddSource( { saved, onSaved, onOpen } ) {
	const [ open, setOpen ] = useState( false );
	return (
		<div className="flux-imports-toolbar">
			<Button
				variant="secondary"
				onClick={ () => {
					onOpen();
					setOpen( true );
				} }
			>
				{ __( 'Add a source', 'flux-importer' ) }
			</Button>
			{ saved ? (
				<p role="status" className="flux-imports-toolbar__status">
					{ sprintf(
						/* translators: %s: the saved source's name. */
						__( 'Saved %s.', 'flux-importer' ),
						saved
					) }
				</p>
			) : null }
			{ open ? (
				<AddSourceDialog
					onClose={ () => setOpen( false ) }
					onSaved={ ( row ) => {
						setOpen( false );
						onSaved( row );
					} }
				/>
			) : null }
		</div>
	);
}

/**
 * The Sources tab (Sources.dc.html): Add a source, then its state and the summary line. The
 * table, Fetch now and the credential dialogs come with the wizard (Task 15).
 *
 * @param {Object} props
 * @param {Object} props.list The URL sources, from `useList`.
 * @return {JSX.Element} The tab.
 */
export function SourcesTab( { list } ) {
	const [ saved, setSaved ] = useState( null );
	const n = list.total;
	// Shown once the list has loaded, and kept while it reads again after a save.
	const toolbar =
		'ready' === list.status || ( 'loading' === list.status && saved );
	return (
		<>
			{ toolbar ? (
				<AddSource
					saved={ saved }
					onOpen={ () => setSaved( null ) }
					onSaved={ ( row ) => {
						setSaved( row.name );
						list.retry();
					} }
				/>
			) : null }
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
		</>
	);
}
