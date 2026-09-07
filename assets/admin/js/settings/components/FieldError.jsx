import { Notice } from '@wordpress/components';
import { messageForError } from '../errorMessages.js';

/**
 * Inline validation message rendered directly under the field it names.
 *
 * @param {Object} props      Props.
 * @param {string} props.code Server error code, or undefined for no error.
 */
export function FieldError( { code } ) {
	if ( ! code ) {
		return null;
	}
	return (
		<Notice status="error" isDismissible={ false }>
			{ messageForError( code ) }
		</Notice>
	);
}
