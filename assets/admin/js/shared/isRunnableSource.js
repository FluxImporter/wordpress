/**
 * Whether a source config holds enough to fetch from.
 *
 * A file source needs an uploaded file; an API source needs a URL. Shared by
 * `MappingStep` (gating the mapping preview) and `ConfigureSourceStep` (gating
 * the Detect setup button) so the readiness rule cannot drift between them.
 *
 * @param {Object} sourceConfig Source config, e.g. `{ type, url }` or `{ type, file_id }`.
 * @return {boolean} Whether the source is ready to run.
 */
export function isRunnableSource( sourceConfig ) {
	const type = sourceConfig?.type ?? '';
	if ( 'api' === type ) {
		return Boolean( sourceConfig.url );
	}
	if ( 'file' === type ) {
		return Boolean( sourceConfig.file_id );
	}
	return false;
}
