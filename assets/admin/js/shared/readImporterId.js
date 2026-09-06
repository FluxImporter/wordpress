/**
 * Reads the importer id the admin page was opened with.
 *
 * This is the same `importer_id` query param the importer list links Run and Edit
 * with, so both wizards can read it the same way.
 *
 * @return {string} The id, or an empty string when the page was opened without one.
 */
export function readImporterId() {
	return (
		new URLSearchParams( window.location.search ).get( 'importer_id' ) || ''
	);
}
