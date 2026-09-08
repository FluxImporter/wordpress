/**
 * Whether the enqueuer reported an AI provider as configured.
 *
 * wp_localize_script() casts scalars to strings, so a PHP true arrives as "1" and a
 * PHP false as "" — a strict boolean check would never see it.
 *
 * @param {Object} [config] Defaults to window.fluxImporterMain.
 * @return {boolean} Whether AI is configured.
 */
export function readAiConfigured( config = window.fluxImporterMain ) {
	const value = config?.aiConfigured;
	return true === value || 1 === value || '1' === value;
}
