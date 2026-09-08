import { Button, PanelRow, TextControl } from '@wordpress/components';
import { __ } from '@wordpress/i18n';

/**
 * A password input that never shows what is stored.
 *
 * The field starts empty whatever the server holds; the caption says whether a
 * value is saved. Typing sends the new value, "Clear saved password" sends an
 * empty string, and an untouched field (value undefined) sends nothing.
 *
 * @param {Object}   props                    Props.
 * @param {string}   props.label              Field label.
 * @param {string}   props.value              Draft value: undefined until touched.
 * @param {boolean}  props.isSet              Whether the server holds a non-empty value.
 * @param {boolean}  props.disabled           Whether the field is locked by a constant.
 * @param {string}   props.lockedHelp         Help text shown instead of the caption when locked.
 * @param {string}   [props.savedText]        Caption when a value is saved.
 * @param {string}   [props.noneText]         Caption when no value is saved.
 * @param {string}   [props.pendingClearText] Caption while a clear is pending save.
 * @param {string}   [props.clearLabel]       Label for the clear button.
 * @param {string}   [props.placeholder]      Placeholder shown once a value is saved.
 * @param {Function} props.onChange           Receives the new draft value.
 */
export function SecretField( {
	label,
	value,
	isSet,
	disabled = false,
	lockedHelp = '',
	savedText = __( 'A password is saved.', 'flux-importer' ),
	noneText = __( 'No password saved.', 'flux-importer' ),
	pendingClearText = __(
		'The saved password will be removed when you save.',
		'flux-importer'
	),
	clearLabel = __( 'Clear saved password', 'flux-importer' ),
	placeholder = __(
		'Enter a new password to replace the saved one',
		'flux-importer'
	),
	onChange,
} ) {
	const pendingClear = isSet && '' === value;
	let caption = noneText;
	if ( pendingClear ) {
		caption = pendingClearText;
	} else if ( isSet ) {
		caption = savedText;
	}

	return (
		<>
			<PanelRow>
				<TextControl
					label={ label }
					type="password"
					autoComplete="new-password"
					value={ value ?? '' }
					disabled={ disabled }
					help={ disabled ? lockedHelp : caption }
					placeholder={
						isSet && ! disabled ? placeholder : undefined
					}
					onChange={ onChange }
				/>
			</PanelRow>
			{ isSet && ! disabled && ! pendingClear && (
				<PanelRow>
					<Button
						variant="link"
						isDestructive
						onClick={ () => onChange( '' ) }
					>
						{ clearLabel }
					</Button>
				</PanelRow>
			) }
		</>
	);
}
