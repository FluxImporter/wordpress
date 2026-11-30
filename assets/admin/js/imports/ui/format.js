/**
 * The admin's language, as WordPress writes it on `<html lang>` ("en-US", "de-DE").
 *
 * @return {string|undefined} A BCP 47 tag, or undefined for the browser's own.
 */
export function adminLocale() {
	const lang =
		typeof document === 'undefined' ? '' : document.documentElement.lang;
	return lang || undefined;
}

/**
 * A count in the admin's language: 1,200 in English, 1.200 in German.
 *
 * @param {number} n The count.
 * @return {string} The formatted number.
 */
export function formatNumber( n ) {
	return new Intl.NumberFormat( adminLocale() ).format( n );
}
