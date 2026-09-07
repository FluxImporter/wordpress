import { __ } from '@wordpress/i18n';

/**
 * Turns a validation code from `PATCH settings` into a sentence for the field.
 *
 * @param {string} code One of the server's codes: range, invalid, locked, unknown.
 * @return {string} Translated message; an unknown code is echoed as-is.
 */
export function messageForError( code ) {
	switch ( code ) {
		case 'range':
			return __( 'This value is out of range.', 'flux-importer' );
		case 'invalid':
			return __( 'Enter a valid value.', 'flux-importer' );
		case 'locked':
			return __(
				'This value is defined in wp-config.php and cannot be changed here.',
				'flux-importer'
			);
		case 'unknown':
			return __( 'This setting is not recognised.', 'flux-importer' );
		default:
			return String( code );
	}
}
