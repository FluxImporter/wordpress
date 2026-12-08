/**
 * The brand header of a Flux Importer page (Task 23b): the site's mark and wordmark, the page's `h1` and its actions,
 * on the site's navy; then core's `.wp-header-end`, under which core moves the admin notices. The same markup as
 * `FluxImporter\Admin\BrandHeader` draws for the PHP screens; the look is the `flux-importer-admin-theme` style's.
 *
 * @param {Object}       props
 * @param {string}       props.title    The page's title.
 * @param {?JSX.Element} props.children The header's actions, if any.
 * @return {JSX.Element} The header.
 */
export function BrandHeader( { title, children = null } ) {
	return (
		<>
			<div className="flux-admin__header">
				<span className="flux-admin__brand" aria-hidden="true">
					<span className="flux-admin__mark" />
					<span className="flux-admin__wordmark">
						<b>flux</b>
						<span>importer</span>
					</span>
				</span>
				<h1 className="flux-admin__title">{ title }</h1>
				{ children ? (
					<div className="flux-admin__actions">{ children }</div>
				) : null }
			</div>
			<hr className="wp-header-end" />
		</>
	);
}
